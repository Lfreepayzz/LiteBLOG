# 整体目标尚未验收通过

本轮中文最终报告，整理日期：2026-12-08。已验证若干快路径、扩展回归和真实数据库并发正确性；**全路径 HTTP P95 <= 20 ms、P99 <= 40 ms、零错误及完整 30 分钟稳定性尚未同时通过**。不承诺未实测的性能、容量或无泄漏。

**30 分钟验收：pending，留待主代理补填。** 委派时最新 `review-final-c10-30m-r2` 正在测；本次离线读取期间，其状态已更新为 `finished / passed=false / completed=false`，见下方保留的失败记录。不能继续写成“仍在运行”，也不能把提前结束当作完成 30 分钟。

本次仅整理已有文件并修改本文，未执行检查程序、压测或复现命令，未发 HTTP/FastCGI 流量、连接数据库、刷新 fixture 或调整运行时。下文“通过”均指已有证据的结论。

## 口径与环境

- 可信业务数据来自项目内隔离站点 `cache/performance-audit/site`：Windows、PHP 8.3.37、libcurl 8.23.0、Nginx 1.28.0、六个独立单 worker PHP-CGI listener、MariaDB 11.4.9；fixture 为 100,000 topics、300,000 posts、30 users、30,000 notifications。[运行记录](../cache/performance-audit/soak/data/review-final-c10-30m-r2/run.json)包含进程创建时间、监听归属、版本和配置 hash。
- Web 配置启用 OPcache/APCu，Redis 未启用；edge cache 与 HTML mirror 均 Off。mirror Off 仍允许应用匿名整页缓存 HIT，不能等同每次完整 SQL/模板渲染。当前登记的 FastCGI transport 为 **Off**，见[运行时登记](../cache/performance-audit/runtime-web/processes.json)与 [r2 配置](../cache/performance-audit/soak/data/review-final-c10-30m-r2/run.json#L137)。未做新的在线探测。
- 八路径为匿名 `home /`、`category /c/1`、`topic /t/1`、`pagination /forum-25`，及登录态 `auth-home /`、`auth-topic /t/1`、`auth-pagination /forum-25`、`auth-me /me`。读负载复用一个经真实 `/me` 验证的 fixture 用户/session，不代表多用户模型。
- 除另注外，时间单位为 ms；HTTP 分位数是收完完整正文的 `total_ms`，吞吐单位为 requests/s。包括失败样本；不用 `valid_total_ms` 代替全部尝试。bench 为 nearest-rank；soak 为 0.1 ms 保守上界直方图。TTFB、PHP `Server-Timing` 与完整 HTTP 不能互换。
- warmup 单列、独立判定，不混入正式采样分母。正文零错误仍可能因 warmup、尾延迟、遥测或身份检查失败而整轮 FAIL；未提供延迟门槛时的 `latency_passed=null` 只代表未验延迟。配置 `cache_state=warm` 是标签，不会主动预热/清空缓存。
- 均为本机 closed-loop 观测，C60 表示 60 个客户端在途请求排队到六个 CGI worker，不是 60 个应用 worker；没有开放到达率或 coordinated-omission 补偿。不同运行条件不能合并成一个“优化后”总体。

## 已落实范围

| 范围 | 已有实现与验证边界 |
| --- | --- |
| 快路径与路由 | 静态资源/匿名 mirror 在入口，登录态和不满足条件的请求回到框架；路由候选优化保留正则语义、HEAD/通配方法、405 Allow 与后注册路由。[入口](../index.php#L31)、[Router](../app/core.php#L272)、[回归](check-performance.php#L95)。静态资源成绩不能替代业务验收。 |
| 版本顺序与 authority | `cache_versions()` 按首次出现顺序保留不同键，去重不按版本值合并；本地版本以文件为跨请求/CLI authority，当前请求内仍 memoize。旧 APCu 值不能覆盖新请求读到的文件版本。[实现](../app/core.php#L1843)、[顺序回归](check-performance.php#L156)、[独立子进程回归](check-performance.php#L177)。Redis 可用时共享版本由 Redis 管理，恢复问题仍见未修事项。 |
| 扩展正确性 | flat/grouped 注册排序、优先级与 ID 平局、单键/配置代际、null/false 缓存值、boot/middleware 排除共享匿名缓存、安全 provider fail-closed、双向 lifecycle conflict、变化/重访 slot 和 preload context 已有回归。[扩展检查](check-extension-surfaces.php#L275)、[上下文回归](check-extension-surfaces.php#L370)。baseline 已含此前 plugin correctness 修复，不能冒充完全原版。 |
| lazy default 与 Quantum | home/category 默认 HTML 放入 fallback closure，仅在无插件/主题覆盖时求值；Quantum home/category 自己输出对应 hooks，避免默认渲染先执行产生重复副作用。[home](../index.php#L378)、[category](../app/core.php#L3568)、[选择 fallback](../app/template.php#L177)、[Quantum home](../templates/quantum/views/home.php#L5)、[Quantum category](../templates/quantum/views/category.php#L7)。topic 仍复用核心 `content`，不宣称所有页面均已 lazy。 |
| metadata / bounded JSON | manifest 完整数组严格比较，fingerprint 与派生结果共用最多 128 项的 request owner；同 ID/version 替换与重访重新识别。JSON 仅缓存非空且 <= 16 KiB 的成功解码结果，FIFO 最多 128 项，保留 JSON error 语义并在 request reset 清空。[实现](../app/plugin.php#L2036)、[回归](check-extension-surfaces.php#L478)。数量界限不是所有插件 helper 的总内存上限。 |
| 写入与后台处理 | 回复/删除/通知按 topic 后 outbox 的锁序，列表与编号页边界一起失效；新任务与过期 lease 交替领取。真实写入和数据库检查的量化结果如下。计数 worker 的 lease/批次校验、500 topic SQL chunk 与去重已在源码，尚无真实 Redis 故障验收。 |

本轮已报告快路径与扩展回归通过；metadata [REPORT](../cache/performance-audit/metadata-20261208-b/REPORT.md#L76)另保留成功命令与覆盖范围。本次未重跑，也不把结构/lint/fixture PASS 扩大为部署验收或“纯 OOP 改造已完成”。入口和核心仍包含过程式路由及全局函数。

## 业务 HTTP

### Off 配置对照

来源：[review-baseline-c6](../cache/performance-audit/http-business/review-baseline-c6/results.json) 与 [review-fixed-c6](../cache/performance-audit/http-business/review-fixed-c6/results.json)。两轮均为原 FastCGI Off 配置、C6、每路径正式 500 次，另有每路径 warmup 6 次。表格每格顺序为 **baseline / fixed**，不是合并分布。

| 路径 | 正式 P50 | 正式 P95 | 正式 P99 | 正式吞吐 | 正式错误/每轮 500 |
| --- | ---: | ---: | ---: | ---: | ---: |
| home | 7.593 / 10.016 | 31.135 / 33.842 | 37.802 / 53.201 | 372.464 / 344.165 | 0 / 0 |
| category | 18.226 / 7.537 | 35.823 / 29.595 | 46.607 / 40.665 | 312.732 / 449.488 | 0 / 0 |
| topic | 6.842 / 7.587 | 28.998 / 31.914 | 39.618 / 57.686 | 470.199 / 486.499 | 0 / 0 |
| pagination | 13.975 / 14.022 | 30.677 / 37.018 | 39.540 / 45.843 | 367.158 / 340.279 | 0 / 0 |
| auth-home | 27.065 / 17.887 | 42.133 / 33.996 | 147.765 / 81.383 | 211.722 / 248.920 | 0 / 0 |
| auth-topic | 17.944 / 18.707 | 41.665 / 41.282 | 147.566 / 44.630 | 241.925 / 257.891 | 0 / 0 |
| auth-pagination | 18.483 / 27.286 | 40.685 / 42.073 | 42.850 / 62.943 | 246.823 / 224.707 | 0 / 0 |
| auth-me | 16.079 / 18.051 | 33.662 / 36.385 | 198.622 / 42.406 | 251.642 / 277.866 | 0 / 0 |

每轮正式共 4,000 次，错误率均 0%；**baseline 整轮 correctness=false，fixed correctness=true，二者 latency/passed 均 false**。fixed 每个路径的 P95 仍 > 20 ms；若干指标上升，不支持全路径加速结论。每路径吞吐来自相应 JSON 的测量时长，不能相加当作混合负载容量。

| 路径 | warmup P50，baseline / fixed | warmup P95 | warmup P99 | warmup 吞吐 | warmup 错误/每轮 6 |
| --- | ---: | ---: | ---: | ---: | ---: |
| home | 50.949 / 122.042 | 52.911 / 123.703 | 52.911 / 123.703 | 103.833 / 46.848 | **5 / 0** |
| category | 39.165 / 84.958 | 40.664 / 86.021 | 40.664 / 86.021 | 141.800 / 67.790 | 0 / 0 |
| topic | 64.988 / 124.439 | 66.266 / 126.004 | 66.266 / 126.004 | 88.419 / 47.122 | 0 / 0 |
| pagination | 55.949 / 50.056 | 67.175 / 51.943 | 67.175 / 51.943 | 86.967 / 110.967 | 0 / 0 |
| auth-home | 45.351 / 27.990 | 47.364 / 34.177 | 47.364 / 34.177 | 120.731 / 167.840 | 0 / 0 |
| auth-topic | 22.616 / 107.100 | 23.486 / 107.517 | 23.486 / 107.517 | 228.309 / 54.719 | 0 / 0 |
| auth-pagination | 20.614 / 21.604 | 21.388 / 25.683 | 21.388 / 25.683 | 248.233 / 209.060 | 0 / 0 |
| auth-me | 17.430 / 18.812 | 18.845 / 20.179 | 18.845 / 20.179 | 284.065 / 263.049 | 0 / 0 |

baseline home warmup 的 5/6 为真实 BUSY/503，失败率 83.333%；baseline 全 warmup 为 5/48，不能被正式样本 0/4,000 掩盖。fixed warmup 为 0/48，但八路径 warmup P95 均超过 20 ms。6 个样本的尾分位数只描述该次观测。

### 传输配置实验

[transport-off-c6-n500](../cache/performance-audit/http-business/transport-off-c6-n500/run.json) 与 [transport-keepalive-c6-n500](../cache/performance-audit/http-business/transport-keepalive-c6-n500/run.json)的被测应用 hash 相同、C6/每路径 500、warmup 6，属于传输实验。下列先列匿名与登录代表路径，其余路径的原始分布见各目录 JSON。

| 配置/阶段 | 路径 | N | P50 | P95 | P99 | 吞吐 | 错误率 |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off，正式 | home | 500 | 8.555 | 29.515 | 33.825 | 455.457 | 0% |
| 全池 keepalive，正式 | home | 500 | 4.945 | 5.340 | 9.417 | 1035.297 | 0% |
| Off，正式 | auth-topic | 500 | 19.531 | 39.422 | 488.199 | 208.755 | 0% |
| 全池 keepalive，正式 | auth-topic | 500 | 15.337 | 16.692 | 60.040 | 362.073 | 0% |
| Off，warmup | home | 6 | 735.114 | 749.454 | 749.454 | 7.967 | 0% |
| 全池 keepalive，warmup | home | 6 | 49.131 | 50.283 | 50.283 | 114.367 | 0% |

两轮正式各 4,000、warmup 各 48 均零正文/传输验证错误，但整轮仍 FAIL。keepalive 八路径正式 P95 为 5.043-16.871 ms；pagination、auth-topic、auth-pagination 的 P99 分别为 83.340、60.040、92.518 ms，且有 warmup 延迟失败。不得把“P95 约 5-17 ms”写成整体验收通过或应用代码提速。

全池 keepalive 随后的 C60 写压测[失败报告](../cache/performance-audit/concurrency/review-write-c60/report.json)保留两波各 60 请求：每波仅 6 个 303，54 个约 20 秒超时，合计错误 108/120（90%）。首波完整 HTTP P50/P95/P99 为 20008.970/20015.259/20015.855 ms。旧报告 `status=starting` 也不能覆盖其 `passed=false` 和超时证据；[独立 cleanup 恢复记录](../cache/performance-audit/concurrency/review-write-c60/cleanup-recovery-20261207-184830.json)通过、剩余 owned topics=0。

有界方案使用 `keepalive 2`、idle timeout 10 ms 或 100 ms，[配置快照](../cache/performance-audit/results/fcgi-transport-bounded-ka2-10ms-20261208/nginx.conf.snapshot#L21)保留具体配置。以下每格为 **home / auth-topic**，C6 还测了另外六路径；C10/C60 仅这两路径。全部 `warmup=0`、`cache_state=unspecified`，含实际 MISS，不能称作受控 warmed/cold 实验。

| 实验/结果 | C；每路径 N | P50 | P95 | P99 | 吞吐 | 错误数 home / auth-topic |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| [KA2 10 ms C6](../cache/performance-audit/http-business/bounded-ka2-10ms-c6-all-n500-20261208/results.json) | 6；500 | 5.153 / 16.832 | 16.457 / 23.561 | 22.494 / 30.405 | 839.292 / 324.023 | 0 / 0 |
| [KA2 100 ms C6](../cache/performance-audit/http-business/bounded-ka2-100ms-c6-all-n500-20261208/results.json) | 6；500 | 5.240 / 15.261 | 8.095 / 17.763 | 30.857 / 36.547 | 847.314 / 365.920 | 0 / 0 |
| [KA2 10 ms C10](../cache/performance-audit/http-business/bounded-ka2-10ms-c10-n120-20261208/results.json) | 10；120 | 15.700 / 33.821 | 36.384 / 59.388 | 42.181 / 85.577 | 497.964 / 265.426 | 0 / 0 |
| [KA2 100 ms C10](../cache/performance-audit/http-business/bounded-ka2-100ms-c10-n120-20261208/results.json) | 10；120 | 20.255 / 34.393 | 116.194 / 101.711 | 130.710 / 120.341 | 328.022 / 218.999 | 0 / 0 |
| [KA2 10 ms C60](../cache/performance-audit/http-business/bounded-ka2-10ms-c60-n120-20261208/results.json) | 60；120 | 90.380 / 52.846 | 164.044 / 381.752 | 198.014 / 409.082 | 451.932 / 267.464 | 0 / 0 |
| [KA2 100 ms C60](../cache/performance-audit/http-business/bounded-ka2-100ms-c60-n120-20261208/results.json) | 60；120 | 91.805 / 183.608 | 197.629 / 354.170 | 210.343 / 427.080 | 427.054 / 265.901 | 0 / 0 |
| [最终恢复 Off C60](../cache/performance-audit/http-business/bounded-off-final-c60-n120-20261208/results.json) | 60；120 | 83.591 / 178.385 | 270.108 / 251.751 | 276.273 / 267.883 | 335.560 / 256.843 | **1 / 0** |

KA2 六组均正文验证零错误，延迟没有全部达标；恢复 Off 的 home 保留 1/120（0.8333%）BUSY/503。最后登记配置为 Off，不能用某组低分位数覆盖高并发或失败结果。Linux FPM 需按所有 Nginx worker/实例汇总 idle keepalive 预算，严格低于共享池的 `pm.max_children` 并预留活跃容量；Windows 单 worker CGI 行为不能外推为 Linux 容量。

### 延迟归因

[HTTP attribution 报告](../cache/performance-audit/results/http-latency-report.md#L63)有 ETW、Nginx 时间、逐连接事件和 source/config hash。独立 C1 对照中，Nginx connect 完成到第一次 FastCGI send 的 P95：home **24.230 ms**、auth-topic **14.335 ms**；connect 操作自身 P95 仅 0.264/0.299 ms。一个实样本的间隔为 21.518 ms，CGI 已 accept 并等待请求头，定位到应用执行前的 Nginx/Win32 连接完成与发送路径。

没有线程调度/调用栈证据，不能进一步断言是某个函数固定 sleep、TCP 握手、Nagle 或客户端固定 20 ms 等待。curl_multi refill 对照未证明主延迟来自 benchmark bug；直接 FastCGI 也不是 HTTP SLO。归因实验保留正式 11,160 次正文验证通过、warmup 15 次真实 BUSY/503 失败及工具失败记录。

**不以独立 HTTP P95 减 PHP/SQL P95 构造耗时预算，也不把不同运行 P95 的差当作因果收益。** 可加减的是同一响应集合的均值或逐请求配对耗时；历史 review-fixed 没有完整逐请求 transfer 样本，不能事后还原其精确尾部拆分。

## 并发写与完整性

[review-final-write-c60/report.json](../cache/performance-audit/concurrency/review-final-write-c60/report.json)为完成且正确性通过的一轮：433 次写请求、验证错误 0、deadlock 计数前后均 0；无自动重试/跳转，登录重定向未冒充成功。包括同 actor 的两个独立真实 session、不同 actor 回复、bookmark/like 双 toggle、删除与通知 worker 重叠、单次写入缓存失效及实际 SQL 状态核对。

| 写入阶段 | N | P50 | P95 | P99 | 吞吐约值 | 错误率 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| same-actor 首波，未剔除冷启动影响 | 60 | 3678.427 | 3923.748 | 3931.716 | 15.2 | 0% |
| same-actor 第二波 | 60 | 274.511 | 536.018 | 565.620 | 102.6 | 0% |
| mixed-actors 第一波 | 60 | 361.410 | 604.075 | 631.049 | 92.2 | 0% |
| mixed-actors 第二波 | 60 | 314.431 | 568.961 | 581.865 | 99.5 | 0% |

吞吐约值按原始波次 `requests / seconds`（3.954、0.585、0.651、0.603 秒）计算，只覆盖该波；无独立 warmup，也不是受控 cold/warm A/B。两波 mixed-actors 合并的真实 120 样本 P50/P95/P99 为 **354.674/584.995/628.819 ms**，不是两次 P95 的平均值。正确性 PASS 不表示写延迟通过 20/40 ms。该轮[cleanup](../cache/performance-audit/concurrency/review-final-write-c60/report.json#L14549)通过、剩余 owned topics=0，受保护 seed hash 前后相同。

真实数据库完整性证据采用完整的 [integrity-20261207-192408-8ae4448fe17f.json](../cache/performance-audit/runtime-db/results/integrity-20261207-192408-8ae4448fe17f.json)，**36/36 断言通过**；不拿稍后的 preflight 替代 full run。

- **66,000 帖永久删除**：native prepares 下真实 SQL 成功，修复了超过参数上限的 SQL 展开；关系行、积分 ledger、266 个附件元数据清理和控制行不变已验证。调用耗时 **18064.954 ms**；deletion case 含准备/回滚为 65858.780 ms，整套 full run 为 77727.766 ms。进程生命周期 allocated peak **37,748,736 bytes = 36 MiB**，不是纯函数增量或 Web worker RSS。
- 删除仍是一整个事务，[源码](../app/core.php#L965)仍收集全部 post IDs 并交给同步 hooks/async payload。测试中的 async event 含完整 66,000 IDs，JSON **462,062 bytes**；外层事务保持打开后回滚，验证 rollback/清理后业务快照恢复。未运行该 async consumer，不能宣称其端到端投递/消费完成或删除实现已全程 bounded。
- **管理员角色服务**：当前准确名称是 `AdminUserRoleService`，先数据库级 advisory lock，事务内读取 active-admin 集合为普通 `SELECT ... ORDER BY id`，**没有 `FOR UPDATE`**；只有操作目标 user 行取 `FOR UPDATE`。[集合读取](../app/admin.php#L538)、[用户目标行](../app/admin.php#L1198)、[举报目标行](../app/admin.php#L629)。不能写成“先锁全部管理员再锁目标”。
- 两条独立连接真实执行服务，观察到 B 等待 A 的 `GET_LOCK`，A commit 后 B 读到新管理员集合；成功/异常路径在 worker 尚存活时均释放 advisory lock，异常回滚。另与真实 `PrivateMessageService::send` 交错：PM 先持较小 user，角色操作等待该目标行，PM 完整提交正文/通知/audit 后角色继续，deadlock 0。[交错证据](../cache/performance-audit/runtime-db/results/integrity-20261207-192408-8ae4448fe17f.json#L644)。最后一个 active admin 的 HTTP handler 保护未在此 fixture 中实测。

## 数据库与微基准

[database-check-20261207-174731-46e674.json](../cache/performance-audit/runtime-db/results/database-check-20261207-174731-46e674.json)归档 **9/9 checks passed**：fixture 指针/participants、真实 feed 与页 25 参考匹配、通知查询、bounded/exact count、回滚失效、两条 PDO 事务、新/过期 outbox 与 extension job 公平性、迁移幂等与实际 markdown/site-stats 兼容性。连接释放验证通过，fixture 连接返回空集合。

| SQL 范围 | 单次 read_ms | 后续 ANALYZE query time ms | 主要访问证据 |
| --- | ---: | ---: | --- |
| 首页 31 行 | 130.7931 | 0.421726 | `ix_topics_activity` range，关联表主键 |
| 分区 31 行 | 14.2121 | 0.307408 | `ix_topics_category_activity` range |
| 页 25 边界 | 44.0667 | 2.862385 | `ix_topics_activity` ref，返回 2 行 |
| 页 25 正文 31 行 | 8.1032 | 0.335040 | `ix_topics_activity` range |
| 通知列表 30 行 | 6.1555 | 0.233868 | `ix_notifications_user_created` |
| exact / capped count | 39.7637 / 1.6803 | 40.638891 / 0.541893 | exact 保留；分页 count 上限 2500 |

这是独立单次读与随后 ANALYZE 的观测，**不是 P50/P95/P99，也不证明它们的差由索引造成**。保留原始 SQL、EXPLAIN/ANALYZE、行数和诊断查询；未根据短样本盲加索引，诊断强制连接顺序不能当已部署改动。归档 source signature 为 `85ffaa88e0ef...`，不是后续全部修改的重新验收。

PDO [当前默认](../app/core.php#L810)为 native prepares；persistent 仅在 `LITEBBS_DB_PERSISTENT=1` 时 opt-in。本地 Web 实验/r2 的运行参数确为 `1`，完整性 CLI 证据则为 `persistent=false`。这不代表所有部署持久连接默认开启，更没有固定毫秒收益结论。

metadata 以 [metadata-20261208-b/REPORT.md](../cache/performance-audit/metadata-20261208-b/REPORT.md)为准：20/60/100 个生成 manifest、两版本共六次 CLI 运行均通过。每种操作一次 first sweep，随后 31 个 sample，每 sample 10 次完整 sweep；下表仅为 **60 plugins 的 warm batch ms**。

| 操作 | calls/batch | baseline batch P50 / P95 | current batch P50 / P95 | batch P50 降幅 |
| --- | ---: | ---: | ---: | ---: |
| hooks，17 kinds | 10200 | 339.9619 / 426.6846 | 8.2425 / 8.8248 | 97.58% |
| relationships | 600 | 18.5247 / 22.0184 | 0.3651 / 0.4253 | 98.03% |
| config decode | 600 | 9.9015 / 11.0437 | 0.1867 / 0.2585 | 98.11% |

**约 98% 只属于这些 warm metadata batch，不是 HTTP 提速或吞吐增益。** 报告未汇总 batch P99；不能编造单请求分位数。first-sweep config decode 并非一致更快；100-plugin measured allocated peak 从 6 MiB 增至 8 MiB。2048 项 churn 后两类缓存各 128 项、同 ID/version 替换/重访和 request reset 均验证；这不证明全应用或长期 worker 无泄漏。该对照为 isolated-site baseline 对 root current，未据此重新刷新/测量 HTTP。

历史 [cache-final-current](../cache/performance-audit/cache-final-current/results.json)及[静态资源 HTTP](../cache/performance-audit/http/results.json)仍保留，但仅是算法/文件缓存/静态 asset 微基准；旧默认 15 ms 同键争用实验有 25/30 次 503，不能省略失败或替代本轮业务结果。当前[匿名等待](../app/core.php#L1314)默认 100 ms、通用 caller 15 ms，可配 0..200 ms；这是等待预算，不是实际延迟或 20 ms HTTP 保证。

## 30 分钟 Pending

**完整 1800 秒 C10 验收仍 pending，主代理待补。** 下列失败是最终报告的一部分；不得删除旧目录、只保留零错误窗口，或将未完 run 的 `stability_passed=null` 写成稳定。

| 尝试/阶段 | 实际时长；N | P50 | P95 | P99 | 吞吐 | 错误与结论 |
| --- | --- | ---: | ---: | ---: | ---: | --- |
| [旧 C6 partial](../cache/performance-audit/soak/data/review-final-c6-30m/results.json)，正式 | 309.069303 s；72321 | 21.7 | 45.3 | 107.6 | 233.996 | 6/72321（0.008296%），监控在约 300 s 退出；FAIL |
| [旧 C10 preflight](../cache/performance-audit/soak/data/review-final-c10-30m/results.json) | 未进入 warmup/正式；N=0 | N/A | N/A | N/A | N/A | 1 秒限制的 fixture query/count 预检超时，SQLSTATE 70100；FAIL |
| [r2 warmup](../cache/performance-audit/soak/data/review-final-c10-30m-r2/results.json#L14) | 0.360351 s；80 | 31.975 | 130.691 | 163.413 | 222.006 | 0/80，latency=false |
| r2 正式窗口 0-60 s | 60 s；22014 | 22.4 | 48.0 | 97.8 | 366.900 | 0，latency=false |
| r2 正式窗口 60-120 s | 60 s；23063 | 21.7 | 44.8 | 81.6 | 384.383 | 0，latency=false |
| r2 正式末段 120-122.699 s | 2.699106 s；231 | 24.4 | 201.2 | 210.6 | 85.584 | 10 次 harness cancellation，非完整窗口 |
| [r2 正式合计](../cache/performance-audit/soak/data/review-final-c10-30m-r2/results.json#L1148) | 122.699106 s；45308 | 22.1 | 46.3 | 96.6 | 369.261 | 10/45308（0.022071%）；FAIL，completed=false |

旧 C6 的 6 次 curl 42 为中止在途请求，旧格式记作 status 0，不能解释成应用发出了 HTTP 0。r2 明确保存 45,298 个 200 与 10 个 `cancelled / harness_cancellation`，保留于[failures](../cache/performance-audit/soak/data/review-final-c10-30m-r2/failures.jsonl)，均进入尝试/错误/延迟分母；业务响应验证失败与 harness 取消须分清。

r2 [run](../cache/performance-audit/soak/data/review-final-c10-30m-r2/run.json)记录 UTC 19:39:55 启动、19:40:00 进入正式采样；[status](../cache/performance-audit/soak/data/review-final-c10-30m-r2/status.json)于 **2026-12-07T19:42:34Z** 记录提前失败：`Fixture PDO failed; SQLSTATE 70100 (details redacted)`。正文零错误的前两个完整窗口已经超过 20/40 ms，不能作为通过依据。窗口原文见 [time_windows.jsonl](../cache/performance-audit/soak/data/review-final-c10-30m-r2/time_windows.jsonl)。

r2 `telemetry_passed=true`，DB 已采 121 次、missed/gap=0，但 DB/process/overall stability 均 `null`，不足默认至少四个完整窗口。`source_config_stable=false`，run 另保留末次 process/listener check 超时证据；此门禁失败不能直接推断某一源码已变化，也不能绕过后写 PASS。SQLSTATE 70100 的进一步诊断和完整复测交由主代理，本次不执行。

主代理完成后在本小节补填，当前均为 **pending**：

- 新 run 的唯一目录、完整 1800 秒发起负载与 bounded drain、UTC 起止、`completed`、before/after source/config hash 和进程身份。
- warmup、整体、八个路径及每个 60 秒窗口的 P50/P95/P99、吞吐、错误数/率、HTTP/curl/取消分类及所有门槛判定；不能只填总体均值。
- PHP/Nginx/generator 的 RSS/private bytes/threads/handles 全窗口趋势、间隔 CPU rate、采样缺口与 growth violations；CPU 累计值自然增长不代表泄漏。
- fixture 同时连接数、active threads、事务数/最老事务年龄、全局连接/运行线程的窗口趋势；累计 `Connections` 增长不能当连接泄漏，采样最大值也不是精确瞬时峰值。
- `telemetry_passed`、DB/process/overall `stability_passed` 与最终 `passed`；完整时长、业务门槛、遥测、源配置/身份稳定任一不满足，继续明确 FAIL/pending。

## 未修问题

- **Redis outage/recovery 与默认 namespace 隔离**：故障期间仅本地失效，没有持久补偿通道，恢复可重新暴露 outage 前共享 generation/payload 至 TTL；默认 Redis prefix 为通用 `litebbs`，未自动按站点隔离。[版本失效](../app/core.php#L1934)、[shared key](../app/core.php#L1112)、[session prefix](../app/core.php#L795)。没有真实 Redis 故障/恢复、多节点验收。
- **PluginNotifications 外层事务提前失效**：`send()` 检测已有事务后直接创建，再立即 `invalidate_user_cache()`，可能在外层 commit 前被旧数据重新填充；未加入可靠 post-commit 补偿。[源码](../app/plugin.php#L3812)。
- **浏览计数 worker 全事务与 set 内存**：500-topic SQL chunk 没有缩短整批事务；Redis HSCAN 去重 `$seen` 仍随整批不同 ID 增长，需要持久子批 checkpoint 才能约束恢复规模。[事务](flush-topic-views.php#L38)、[去重集合](flush-topic-views.php#L98)。
- **大删除 hooks 全 ID payload**：参数上限问题已修，但完整 ID 数组、同步 hooks、async JSON 与长事务仍在；18 秒/36 MiB 实测不能写成“大删除高性能且 bounded”。[源码](../app/core.php#L974)。
- **config/mirror 竞态**：请求可先读旧 config，配置写入者替换文件并推进 `page-shell`，旧请求再读新 generation，把旧配置渲染与新代际绑定发布；未建立配置与 generation 的一致快照协议。[读取/发布](../app/core.php#L53)、[home 取版本与 shell](../index.php#L316)、[mirror 验版本](../index.php#L162)。
- **浏览器/代理 freshness**：默认 `max-age=120` 加 `stale-while-revalidate=90`，服务器 generation 失效不会主动清除浏览器已有 fresh HTML；默认可旧 120 秒并在后续 90 秒 revalidate 时服务 stale，代理错误兜底还可能更久，不是全链路 2 秒新鲜度。[响应策略](../app/core.php#L1265)、[部署说明](performance.md#L46)。

没有 Linux PHP-FPM、真实 Redis 及部署态持续验收；Windows/APCu 回归、CLI allocated peak 或短时六 CGI 观测都不能支持“高并发容量已验收”“无泄漏”或“框架纯 OOP 已完成”。

## 复现与溯源

以下为从项目根目录直接调用的**后续复现说明，本次未执行**。使用已登记隔离运行时、新唯一 label，并先确认没有正在运行的 soak/其它负载；测试工具不会替代站点部署或自动恢复历史源码。完整性命令会真实写隔离 fixture 后回滚/清理，不能与 soak 并行。旧 `soak/data/start-soak.ps1`、README 的 C6/九路径与 `--run/--smoke` 是历史接口，当前以直接工具为准。

```powershell
# 快路径/扩展回归；结构与全量 lint 入口为 scripts/check.ps1（需 PATH 中的 PHP）
& ".\cache\performance-audit\php\php.exe" -n scripts/check-performance.php
& ".\cache\performance-audit\php\php.exe" -n scripts/check-extension-surfaces.php
& ".\cache\performance-audit\php\php.exe" -n scripts/check-extension-surfaces.php --plugin-fixtures

# C6，八路径各 500 正式 + 6 warmup；warm 标签不会清空/改变缓存
& ".\cache\performance-audit\php\php.exe" -n -d extension_dir=cache/performance-audit/php/ext -d extension=curl -d sys_temp_dir=cache/performance-audit/runtime-web/temp scripts/bench-business.php --requests=500 --concurrency=6 --warmup=6 --cache-state=warm --expect-mirror=off --enforce-latency --p95-ms=20 --p99-ms=40 --max-error-rate=0 --compact

# C10，1800 秒发起负载，另保留在途 drain；不是一次 30 秒 smoke
& ".\cache\performance-audit\php\php.exe" -n -d extension_dir=cache/performance-audit/php/ext -d extension=curl -d extension=pdo_mysql -d sys_temp_dir=cache/performance-audit/runtime-web/temp scripts/soak-performance.php --duration=1800 --concurrency=10 --window=60 --warmup=10 --expect-mirror=off --p95-ms=20 --p99-ms=40 --max-error-rate=0

# 写并发：新 label，不覆盖旧失败；工具有 finally cleanup 和子进程 deadline/reap
& ".\cache\performance-audit\php\php.exe" -n -d extension_dir=cache/performance-audit/php/ext -d extension=pdo_mysql -d extension=mbstring -d extension=curl scripts/check-concurrency.php --label=report-rerun-write-c60 --requests=60 --concurrency=60 --reply-rounds=2 --toggle-rounds=20 --timeout-ms=20000 --worker-seconds=45 --compact

# SQL/计划与完整性；后者包含 66000 帖删除回滚和 PM/role 真实交错，可超过 60 秒
& ".\cache\performance-audit\php\php.exe" -n -d extension_dir=cache/performance-audit/php/ext -d extension=pdo_mysql -d extension=mbstring scripts/check-database.php
& ".\cache\performance-audit\php\php.exe" -n -d extension_dir=cache/performance-audit/php/ext -d extension=pdo_mysql -d extension=mbstring -d memory_limit=256M scripts/check-audit-integrity.php

# metadata CLI 对照；将 60 分别替换为 20、100；isolatedsite 必须是相应 baseline
& ".\cache\performance-audit\php\php.exe" -n scripts/bench-metadata.php baseline report-rerun-001 60 isolatedsite
& ".\cache\performance-audit\php\php.exe" -n scripts/bench-metadata.php current report-rerun-001 60 root
```

有界传输实验通过同一 `bench-business.php`：C6 八路径各 500，C10/C60 加 `--cases=home,auth-topic`、各 120，均 `--warmup=0`；复现必须采用各轮保存的 Nginx/PHP/env 快照，不能在负载中切配置或把当前 Off 命令当 keepalive 重现。测 cold 需另行控制冷状态并 `--cache-state=cold --warmup=0`，保留 first wave/BUSY，不能用本表 warm 标签替代。

应用 SHA-256 前 12 位用于辨识下列组，完整值及 before/after 见相应 run/report，不是 Git commit：

| 证据组 | core.php | plugin.php | 边界 |
| --- | --- | --- | --- |
| review-baseline-c6 | `5bd9869513e3` | `eaa371e734b2` | 已含早前 plugin correctness fix；benchmark 也不同于 fixed |
| review-fixed-c6、Off/keepalive C6、KA2 实验 | `2949a8ba4ef2` | `eaa371e734b2` | 传输对照应用 hash 相同；不可覆盖后续修复/metadata 的验收 |
| final-write-c60 | `bd08593d00fb` | `0cc03c817605` | admin hash `86b20f8d5a45...`，早于最终 PM 锁序修复 |
| integrity full、r2 | `bd08593d00fb` | `0cc03c817605` | admin hash `9ded8dbd2611...`；integrity 源稳定，r2 最终身份/稳定门禁失败 |

review 两轮 index hash 同为 `c5a1a7826778...`；因此这个对照也不能孤立证明 lazy-default 的增益。baseline 工具 hash 与 fixed 不同，短轮顺序、warmup 和主机活动也不同，不作严格受控 A/B 宣称。metadata 另测 root current，完整源文件 hash 在[六份 metadata JSON](../cache/performance-audit/metadata-20261208-b/)；不能默认它已包含在较早 Web 成绩内。

| benchmark/check 工具 | 已记录 SHA-256 |
| --- | --- |
| [bench-business.php](bench-business.php)，review baseline | `2f3b7f1dcaa9c3852551c0a907f7b11fc2bcdbc6659159f0c294c1e867b752f1` |
| bench-business.php，fixed/传输/r2 | `23b91b646a531bdbf69e6ae3b12ce621973287e7764299b0042c47feab501153` |
| [check-concurrency.php](check-concurrency.php)，final-write | `e4a8fcf4cd23ad73b6c0a1ab4e52daa191d0774961f0225fd3b3045688d52d4d` |
| [check-audit-integrity.php](check-audit-integrity.php)，full | `72fa8d5889e2665e4b79df4f9b2bb39899aa54db584aacc4b84c459b7b29622c` |
| [bench-metadata.php](bench-metadata.php)，六次 final | `f17dd296f705d0b996a0bef13e0f8decd72793179ad81845f3b83652b878a34a` |
| [soak-performance.php](soak-performance.php)，r2 | `0ac4f1e81f3f56ddb0bdce665d9e855a92f4b312980f9372253927d474a07f23` |
| [monitor-performance.ps1](monitor-performance.ps1)，r2 | `732000b90ff37164a3c9cbacb4ceb07f4bb652aa1cc5eff3eb180d739a6245de` |

业务目录保留 `run.json`、`results.json`、逐路径 JSON；写入保留 `report.json`、`requests.jsonl`、owned/worker/cleanup 证据；soak 保留 run/status/results、time windows、process CSV/JSON/windows、DB CSV 与 failures。复核先比被测 site、工具、配置、fixture signature 和身份，再比较同阶段同口径数值；结果不支持的性能承诺继续保持未验收。
