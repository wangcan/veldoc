# 礼金发放规则与定时任务扫描流程（研发环境视角 · 结合 13811974106）

> 前篇：`.requirements/info/wallet-user-win-prize.md`（礼金模块总览与到账流程）。
> 本篇在研发环境（`yudao-server/src/main/resources/application-dev.yaml`）语境下，结合测试账号 **13811974106** 的礼金记录，进一步阐述礼金发放规则，并详细介绍定时任务 `PayWalletUserWinPrizeSyncJob` 的扫描规则与执行流程。
> 生成日期：2026-11-20。

## 1. 环境事实（分析前提）

### 1.1 研发环境与测试环境共用一套数据库

`application-dev.yaml` 与 `application-test.yaml` 的数据源**完全一致**，均为同一个腾讯云 MySQL 实例的 `ruoyi-vue-pro` 库：

| 配置项 | dev（application-dev.yaml） | test（application-test.yaml） | 结论 |
| --- | --- | --- | --- |
| datasource.master.url | `jdbc:mysql://sh-cdb-pygnrd8o.sql.tencentcdb.com:58729/ruoyi-vue-pro` | 同左（逐字符一致） | **共用业务库**：`pay_wallet_user_win_prize`、`pay_wallet`、`pay_wallet_transaction`、`member_user`、`infra_job`、`infra_job_log`、`QRTZ_*` 全部同库 |
| spring.redis | `127.0.0.1:6379` db 14 | `172.17.16.122:8097` db 14 | **Redis 按环境隔离**：礼金防抖键（checkTip）、钱包创建 Redis 锁只在各自环境生效 |
| spring.quartz | auto-startup: true，jdbc JobStore，isClustered: true，25 线程 | 同左 | **两个环境的实例构成同一个 Quartz 集群**（见 3.2） |

> 按项目红线本文档不做任何数据库操作；13811974106 的礼金记录内容依据代码规则推导，核对方法见第 5 节。

### 1.2 13811974106 是指定的测试账号

- 该手机号被写入基础配置 `application.yaml` 的 `yudao.sms-code.special-mobiles`（与 18945072305 并列）：发送短信验证码时**不走随机数，固定验证码**（当前为 `6666`，`SmsCodeServiceImpl.createSmsCode`），登录测试无需真实读短信。
- 本机（测试环境实例）日志可佐证其长期作为测试账号使用：
  - `2026-07-31 15:00` `/app-api/member/auth/sms-login`，参数 `{mobile=13811974106, code=9999, registerChannel=lptAPP, loginFlag=2}`（六品堂 APP 渠道）；当日多次 `send-sms-code`（scene=1）下发的验证码均为固定值 9999；
  - `2026-11-18 16:11/16:16` `send-sms-code`（scene=1）→ RocketMQ → 腾讯云短信实发成功，验证码固定 `6666`，签名"六品堂/杭州六品文化创意"。
- **注册方式**：短信登录时 `createUserIfAbsent(mobile)` 自动注册（注册即登录，见 `auth-mobile.md`）。该账号早已注册，`member_user` 中存在 mobile=13811974106 的记录（`uk_mobile` 唯一）。

### 1.3 该账号的礼金操作发生在测试环境实例

- 13811974106 的注册、礼金登记（`/admin-api/pay/wallet-user-win-prize/add`）与领取操作均在**测试环境实例**上执行，因此**研发环境本机日志没有任何礼金记录**（已核实：本机 `/var/logs/yudao-server.log` 及全部归档中"礼金/同步礼金充值"关键字 0 命中）。
- 但因两环境**共用业务库**：这些礼金记录对研发环境实例完全可见——研发实例的定时任务会扫到并可能实际执行入账（见 3.2 集群语义）。换言之，**"记录在测试环境产生"不等于"入账一定发生在测试环境实例"**。

## 2. 结合 13811974106 阐述礼金发放规则

### 2.1 该账号一条礼金记录的完整形态

`pay_wallet_user_win_prize`（多租户插件自动追加 `tenant_id`，DO 未映射该字段但表内有）：

| 字段 | 该账号记录的取值推导 |
| --- | --- |
| mobile | 13811974106（Long 存储） |
| prize_price | 单位分，非 0 且 ±100000 内；正数=充值、负数=扣减 |
| user_id | **add 时即回填**：该手机号已注册，`memberUserApi.getUserByMobile` 命中（须与管理员同租户，见 2.3） |
| status / claim_time | 因 user_id 命中，add 接口**同事务内即时入账** → 通常 `status=1` 且 `claim_time ≈ create_time` |
| remark / operator | 备注 ≤10 字、操作人 ≤5 字 |
| tenant_id | 登记操作的管理员所属租户（管理后台请求头 tenant-id） |

### 2.2 已注册账号 vs 未注册账号的发放规则差异

| 场景 | user_id | 到账时机 | 领取粒度 | 流水 bizId |
| --- | --- | --- | --- | --- |
| **add 时已注册（13811974106 属于此列）** | 插入即回填 | **add 事务内即时入账**（`userPayWalletByPhone(userId, mobile, isMarketing=false)`） | 一次 1 条（`limit 1`） | 礼金记录 id |
| add 时未注册 | null，挂起 status=0 | 三条触发路径（定时任务 / App `syncPayWallet` / 活动页 `userWinPrize`） | 定时任务&sync：一次 1 条；活动页：该手机号**全部**待领记录 | 记录 id；活动页批量为 `"0"` |

> 推论：对 13811974106 这类常驻测试账号，**后台 add 接口本身就是即时到账通道**，定时任务对它只是兜底（例如 add 时同租户下未查到用户的边缘情况、或历史遗留 status=0 记录）。

### 2.3 租户规则（影响"能否发放"的隐性条件）

- `pay_wallet_user_win_prize` **不在** `yudao.tenant.ignore-tables`（application.yaml），`member_user` 为 `TenantBaseDO`：两者 SQL 均被 `TenantLineInnerInterceptor` 自动拼接 `tenant_id = 当前租户`。
- 因此发放成立需同时满足：**登记礼金的管理员租户 = 该手机号会员所在租户**。若跨租户登记（管理员 A 租户登记，会员在 B 租户），扫描时 `getUserByMobile` 查不到用户，记录将**永久挂起**（status=0，且无任何日志提示，仅 `continue`）。
- 13811974106 已注册且可正常登录领取，说明其记录的租户与会员一致，正常情况下均已即时入账。

### 2.4 金额入账规则（正/负礼金）

- 正数：`addWalletBalance(RECHARGE)` → `pay_wallet.balance += x, total_recharge += x`（CAS 无条件加），流水 `bizType=1 充值`、`price=+x`。
- 负数：`freezePrice(|x|)`（`balance -= x, freeze_price += x`，CAS `balance >= x`，余额不足直接抛 `WALLET_BALANCE_NOT_ENOUGH`）→ `reduceWalletBalance(RECHARGE_REFUND)`（`freeze_price -= x, total_recharge -= x`），流水 `bizType=2 礼金扣减`、`price=-x`。
- 钱包不存在时 `getOrCreateWallet`（Redis 锁 `getOrCreateWallet` 防并发重复创建；注意 dev/test Redis 隔离，两环境的创建锁互不可见，靠查询幂等兜底）。

## 3. 定时任务扫描的规则流程（详细介绍）

任务类：`yudao-module-pay-biz/.../job/wallet/PayWalletUserWinPrizeSyncJob`，Spring Bean 名 **`payWalletUserWinPrizeSyncJob`**，实现 `JobHandler`，标注 **`@TenantJob`**。

### 3.1 任务如何被注册与调度（研发环境）

1. 仓库种子 SQL（`sql/mysql/ruoyi-vue-pro.sql`）中**没有**该任务的 `infra_job` 数据（已核实 0 命中）→ 任务是通过管理后台「基础设施 → 定时任务」**手工创建**的，落在共用库：
   - `infra_job` 表：`handler_name = payWalletUserWinPrizeSyncJob`、cron 表达式、`retry_count`/`retry_interval`、状态（开启/暂停）——**cron 存在库里，仓库中不可见**；
   - `QRTZ_*` 表：`JobServiceImpl.createJob → SchedulerManager.addJob` 以 handlerName 为 JobKey/TriggerKey 持久化 JobDetail + CronTrigger。
2. Quartz 使用 **JDBC JobStore**（`job-store-type: jdbc` + `LocalDataSourceJobStore`），任务定义与触发器持久化在**应用数据源**（即共用的腾讯云库）中；应用重启后由 Quartz 自行从 QRTZ 表恢复调度，`initialize-schema: NEVER`（表结构已手动建好）。
3. 研发环境 `spring.quartz.auto-startup: true`（yaml 注释虽写"本地开发环境，尽量不要开启 Job"，但**实际值为 true，研发环境的调度器是开启的**），`wait-for-jobs-to-complete-on-shutdown: true`。

### 3.2 研发/测试实例构成同一个 Quartz 集群（关键）

dev 与 test 实例：同一个数据库（QRTZ 表同库）、同一个 `scheduler-name: schedulerName`、`isClustered: true`（`clusterCheckinInterval: 15000`，misfire 阈值 60s）。因此：

- 两环境的在线实例组成**一个逻辑 Quartz 集群**，每个触发点到点时**只有一个节点**抢到并执行该任务；
- 13811974106 的礼金记录虽在测试环境产生，**扫描任务完全可能被研发环境实例抢到执行**——执行日志（`【定时任务】同步礼金充值手机号...`）出现在哪个环境取决于谁抢到触发器，这也是"研发环境日志没有礼金记录"的另一种可能成因（除了任务长时间无 status=0 记录可处理时不落任何日志）；
- `JobHandlerInvoker` 标注 `@DisallowConcurrentExecution`：同一任务不会在集群内并发执行。

### 3.3 一次扫描的完整执行链

```
Quartz Trigger 到点（cron 由 infra_job 配置，存于共用库）
└─ JobHandlerInvoker.executeInternal（yudao-spring-boot-starter-job）
   ① 从 JobDataMap 取 jobId / handlerName / param / retryCount / retryInterval
   ② 写 infra_job_log（开始执行，executeIndex = refireCount + 1）
   ③ applicationContext.getBean("payWalletUserWinPrizeSyncJob").execute(param)
   │
   ├─ @TenantJob 切面 TenantJobAspect（yudao-spring-boot-starter-biz-tenant）
   │  ├─ tenantFrameworkService.getTenantIds()   ← 共用库 system_tenant，本地缓存 1 分钟
   │  ├─ 租户列表为空 → 直接返回 null，本轮不执行任何逻辑
   │  └─ tenantIds.parallelStream() 并行：每个租户 TenantUtils.execute(tenantId, ...)
   │     · 强制设置 TenantContextHolder = 该租户（并清除 ignore 标记）
   │     · 单租户异常被捕获记入 results（{tenantId: 根因消息}），不影响其它租户
   │     · 返回 JSON 汇总 → 作为 JobHandler 返回值写入 infra_job_log.result
   │
   └─ 每个租户上下文内：PayWalletUserWinPrizeSyncJob.execute → scanAndSyncPayWallet()
      a. SELECT * FROM pay_wallet_user_win_prize
         WHERE status = 0 AND deleted = 0 AND tenant_id = {当前租户}   ← 租户条件由插件自动拼接
      b. 结果为空 → return 0（本轮无任何日志，infra_job_log 记"同步礼金充值 0 个手机号"）
      c. 按 mobile 去重 → mobileSet（同一手机号多条待领记录只处理一次）
      d. 逐手机号 memberUserApi.getUserByMobile(mobile)
         · 查不到（未注册 / 不属于当前租户）→ continue，记录继续挂起（无日志）
         · 查到 → log.info("【定时任务】同步礼金充值手机号 mobile :{} 充值的对应用户 userId :{}")
      e. userPayWalletByPhone(userId, mobile, isMarketing=false)
         · 再查该手机号 status=0 AND deleted=0 AND tenant_id=当前租户 ... LIMIT 1
           （无排序条件，取数据库返回的首条）
         · 无记录 → log.info("后台礼金充值...未查到中奖名单")，返回 isClaimed=false
         · 有记录 → 回填 user_id / status=1 / claim_time → 汇总 sum=该条 prize_price
         · getOrCreateWallet(userId, MEMBER)（不存在则 Redis 锁保护下创建）
         · sum>0：addWalletBalance(RECHARGE, bizId=记录id)；sum<0：freeze + reduceWalletBalance(RECHARGE_REFUND)
         · 返回 isClaimed=true → 计数 count++（按"手机号"而非"记录条数"计数）
      f. 返回 count → JobHandlerInvoker 汇总各租户结果写 infra_job_log：
         "同步礼金充值 N 个手机号"（N=该租户本轮成功消化的手机号数）
   ④ 异常处理 handleException：到达 retryCount 上限直接抛出；未达上限则 sleep retryInterval 后
      refireImmediately 立即重试整个任务（⚠ 已成功租户会再次执行，依赖幂等，AOP 源码注释明确提示）
```

### 3.4 扫描规则要点归纳

| 规则 | 说明与影响 |
| --- | --- |
| 只扫 `status=0 AND deleted=0` | 已领取记录永不重扫；逻辑删除记录不参与 |
| 租户隔离 + 按租户并行 | 每轮执行 = 对全部租户各扫一遍（parallelStream 并行）；跨租户登记的记录永远扫不到用户 |
| 每轮每手机号只消化 1 条 | `limit 1`：同一手机号积压 N 条需 N 轮任务才消化完（对比：App 活动页一次全领） |
| 手机号必须已注册 | 未注册记录无限期等待用户注册/绑定手机号，无超时、无告警 |
| 全表扫描，无分页/游标 | 待领记录量大时单轮开销线性增长（当前测试库量级可忽略） |
| 失败即整租户重试 | 钱包余额不足（负礼金扣减）等异常导致该租户本轮失败 → 按 infra_job 的 retryCount 立即 refire，成功过的租户重复执行（幂等靠 status=1 与 CAS 更新兜底） |
| 触发频率由库中 cron 决定 | 仓库无 cron 配置；可在管理后台「基础设施→定时任务」查看/调整 `payWalletUserWinPrizeSyncJob` 的表达式 |
| 与其它触发路径的关系 | `GET /admin-api/pay/wallet-user-win-prize/sync-test`、`GET /app-api/pay/wallet/winPrize/syncPayWallet` 调用**同一个** `scanAndSyncPayWallet()`（App 触发时无 @TenantJob 切面包裹，按登录用户租户上下文执行）；活动页 `userWinPrize` 则是 isMarketing=true 的全量领取路径 |

### 3.5 如何观测任务运行（人工核对，不涉库操作红线也可先看后台）

1. 管理后台「基础设施 → 定时任务」：确认 `payWalletUserWinPrizeSyncJob` 存在、状态开启、查看 cron 与重试配置（研发/测试后台看到的是同一份 infra_job 数据）。
2. 「基础设施 → 定时任务 → 任务日志」（infra_job_log）：每次执行的开始/结束/耗时/成功标志/返回结果（"同步礼金充值 N 个手机号" 或各租户异常 JSON）。
3. 实例日志：抢到触发器的实例会输出 `【定时任务】同步礼金充值手机号 mobile :13811974106 充值的对应用户 userId :xxx`——按上文集群规则，需要在研发与测试**两个环境**的日志中查找。
4. 管理后台礼金列表：`/admin-api/pay/wallet-user-win-prize/list?mobile=13811974106` 查看记录状态（status、claim_time、user_id）；`/get-summary` 看金额合计。

## 4. 13811974106 记录的预期生命周期（按规则推演）

```
测试环境管理后台 add（mobile=13811974106, prizePrice=X 分, remark, operator）
   │
   ├─ 校验：11 位手机号 ✓ / 金额非 0 且 ±100000 分内 ✓ / 备注 ≤10 字 / 操作人 ≤5 字 / 批内去重 ✓
   ├─ INSERT pay_wallet_user_win_prize (status=0, tenant_id=管理员租户)
   ├─ getUserByMobile(13811974106) → 命中已注册测试账号 → 回填 user_id
   └─ 同事务即时入账：status=0→1 + claim_time=now
        ├─ X>0：pay_wallet.balance += X，流水 bizType=1(充值) bizId=记录id
        └─ X<0：冻结+扣减，流水 bizType=2(礼金扣减) —— 余额不足则整个事务回滚，
                  add 接口报错（WALLET_BALANCE_NOT_ENOUGH），记录不会落库
（若当时该号在管理员租户下未注册：记录停留 status=0，等待定时任务按 3.3 流程消化，
  每轮 1 条；或用户在 App 活动页 userWinPrize 一次性全领）
```

## 5. 研发/测试共库场景下的注意点

1. **跨环境任务竞争**：研发实例会参与执行测试数据驱动的定时任务（反之亦然）。调试礼金问题时，不能只看一个环境的日志；停掉研发实例的 Quartz（`auto-startup: false`）可避免研发环境"抢跑"测试环境的入账，但会同时停掉所有任务。
2. **到账归属的可观测性**：入账动作发生在哪个实例，日志就在哪个实例；DB 层面（infra_job_log、钱包流水）则是全局一致的，跨环境排查应以库中数据为准（人工查询）。
3. **幂等依赖**：`@TenantJob` 失败重试会重复执行已成功租户；`scanAndSyncPayWallet` 的幂等依赖 `status=0` 过滤 + 钱包 CAS 更新，"查待领→标记→入账"之间无行级锁，极端并发下（任务与用户领取同时进行）存在重复入账的理论窗口（前篇已提示）。
4. **挂起无告警**：未注册/跨租户的 status=0 记录既不报错也无日志，只能通过礼金列表页按 status=0 筛查发现。
5. **验证码通道**：13811974106 当前固定验证码 6666（special-mobiles）；另存在硬编码免验证码通道（18945072305/9999，见 `auth-mobile.md` 2.7）。历史日志显示该测试号曾以 9999 完成短信登录（2026-07-31），说明早期固定码曾为 9999，测试脚本需随配置同步。

## 6. 关键源码与配置索引

| 内容 | 路径 |
| --- | --- |
| 礼金定时任务 | `yudao-module-pay-biz/.../job/wallet/PayWalletUserWinPrizeSyncJob.java` |
| 扫描与入账实现 | `yudao-module-pay-biz/.../service/wallet/PayWalletUserWinPrizeDOServiceImpl.java`（scanAndSyncPayWallet / userPayWalletByPhone） |
| Quartz 调用链 | `yudao-framework/yudao-spring-boot-starter-job/.../handler/JobHandlerInvoker.java`、`scheduler/SchedulerManager.java` |
| 任务管理（infra_job） | `yudao-module-infra-biz/.../service/job/JobServiceImpl.java` |
| 多租户任务切面 | `yudao-framework/yudao-spring-boot-starter-biz-tenant/.../job/TenantJobAspect.java`、`util/TenantUtils.java`、`db/TenantDatabaseInterceptor.java` |
| 租户列表缓存 | `.../service/TenantFrameworkServiceImpl.java`（1 分钟本地缓存） |
| 研发环境配置 | `yudao-server/src/main/resources/application-dev.yaml`（数据源/Quartz/Redis）、`application.yaml`（tenant.enable=true、ignore-tables、special-mobiles） |
