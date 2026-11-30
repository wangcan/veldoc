# 礼金（wallet-user-win-prize）功能模块分析

> 分析范围：`yudao-module-pay/yudao-module-pay-biz` 的 wallet 包（礼金 + 钱包）。
> 入口接口：`/admin-api/pay/wallet-user-win-prize/list`（礼金列表）、`/admin-api/pay/wallet-user-win-prize/add`（礼金添加）。
> 生成日期：2026-11-20。

## 1. 功能概述

礼金模块是本项目在 pay 模块钱包体系上扩展的**免支付直充能力**（代码注释称"书法大赛礼金充值"）：

- 运营在管理后台按**手机号批量**登记礼金（正数=充值、负数=扣减），单位**分**；
- 礼金记录以**手机号为领取凭证**（`pay_wallet_user_win_prize.mobile`），不要求当时用户已注册；
- 用户侧通过三种触发方式将礼金**入账到会员钱包**（`pay_wallet`）：后台添加时的即时入账、定时任务扫描入账、用户在 App 主动领取；
- 入账直接调用 `PayWalletService.addWalletBalance / reduceWalletBalance`，**不走支付单、不走 `pay_wallet_recharge`**，但复用 `PayWalletBizTypeEnum.RECHARGE（充值）/ RECHARGE_REFUND（礼金扣减）` 两个业务类型，钱包流水中表现为"充值/礼金扣减"。

核心类：

| 层 | 类 | 路径（`yudao-module-pay-biz/.../` 之后） |
| --- | --- | --- |
| Controller（admin） | `PayWalletUserWinPrizeController` | `controller/admin/wallet/` |
| Controller（app） | `AppPayWalletUserWinPrizeController` | `controller/app/wallet/` |
| Service | `PayWalletUserWinPrizeService` / `PayWalletUserWinPrizeDOServiceImpl` | `service/wallet/` |
| DO | `PayWalletUserWinPrizeDO`（表 `pay_wallet_user_win_prize`） | `dal/dataobject/wallet/` |
| Mapper | `PayWalletUserWinPrizeMapper` | `dal/mysql/wallet/` |
| 定时任务 | `PayWalletUserWinPrizeSyncJob` | `job/wallet/` |
| Convert | `PayWalletUserWinPrizeConvert` | `convert/wallet/` |

> 注：该表建表 DDL 不在仓库 `sql/` 目录中（人工建表）；无 `update/delete` 管理接口，礼金记录登记后不可改删。

## 2. 数据模型

`PayWalletUserWinPrizeDO`（表 `pay_wallet_user_win_prize`，继承 `BaseDO`，含 creator/updater/create_time/update_time/deleted）：

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| id | Long | 主键 |
| mobile | **Long** | 手机号（数字存储，领取凭证） |
| prize_price | Integer | 礼金金额，**单位分**，可为负（负数=扣减）；有效范围 ±100000 分且非 0（校验常量名带 `YUAN`、错误码文案为"-100,0 至 100,0 元"，与实际"分"语义不一致，注意甄别） |
| status | Integer | 领取状态：0-未领取，1-已领取 |
| user_id | Long | 领取人会员编号（添加时若手机号已注册则回填，领取时必填） |
| claim_time | LocalDateTime | 领取（到账）时间 |
| remark | String | 备注，≤10 字 |
| operator | String | 操作人，≤5 字 |

## 3. 接口罗列

### 3.1 管理后台 `/admin-api/pay/wallet-user-win-prize/*`（`PayWalletUserWinPrizeController`）

| 接口 | 方法 | 权限码 | 入参 | 说明 |
| --- | --- | --- | --- | --- |
| `/list` | GET | `pay:wallet-user-win-prize:query` | `PayWalletUserWinPrizePageReqVO`：mobile(精确)、status、operator(模糊)、createTime(区间)，继承 PageParam | 礼金记录分页，按 id 倒序；返回 `PayWalletUserWinPrizeRespVO`（mobile 转 String，prizePrice 转 BigDecimal） |
| `/add` | POST | `pay:wallet-user-win-prize:create` | `PayWalletUserWinPrizeAddReqVO`：prizePrice(分)、mobile(多个英文逗号分隔)、remark、operator | **批量新增礼金**；校验金额/手机号格式(11 位 1 开头)/批内去重/备注长度；逐手机号插入 status=0 记录；若手机号已注册则**立即入账一条**（见 4.2） |
| `/sync-test` | GET | `pay:wallet-user-win-prize:create` | 无 | 手动触发一次 `scanAndSyncPayWallet()`（与定时任务同逻辑） |
| `/get-summary` | GET | `pay:wallet-user-win-prize:query` | 同 `/list` 的过滤条件 | 返回 `SUM(prize_price)` 合计（`PayWalletUserWinPrizeSummaryRespVO.totalPrizePrice`，分） |

### 3.2 用户 App `/app-api/pay/wallet/winPrize/*`（`AppPayWalletUserWinPrizeController`，均 `@PreAuthenticated`）

| 接口 | 方法 | 入参 | 说明 |
| --- | --- | --- | --- |
| `/userWinPrize` | GET | `activityMobile`（可选） | **用户中奖金额查询 + 活动页领取入口**。返回 `PayWalletUserWinPrizeVO{isClaimed, balance(分), mobile}`；携带 `activityMobile` 时可顺带把手机号绑到当前用户（仅当前用户无手机号且该号未被他人占用时），并一次性领取该手机号**全部**待领礼金（见 4.3） |
| `/syncPayWallet` | GET | 无 | 用户端主动触发 `scanAndSyncPayWallet()`，实现"及时到账" |

### 3.3 关联的钱包接口（礼金最终去向 / 用户可见视角）

| 接口 | 方法 | 说明 |
| --- | --- | --- |
| `/app-api/pay/wallet/get` | GET | 获取（不存在则创建）当前会员钱包，余额即含礼金入账 |
| `/app-api/pay/wallet-transaction/page`、`/get-summary` | GET | 钱包流水分页/统计，礼金入账流水 `bizType=1 充值`（正数）或 `2 礼金扣减`（负数） |
| `/app-api/pay/wallet-recharge/create`、`/page` | POST/GET | **普通充值**（走支付单支付回调），与礼金免支付直充形成对照 |
| `/admin-api/pay/wallet-transaction`（`PayWalletTransactionController`） | GET | 后台查询钱包流水 |

> 两端 Controller 上的 `@LiupinMcpTool` 注解为项目自定义标记（标记该接口可被 MCP 工具调用），与业务逻辑无关。

## 4. 礼金到账流程（重点）

### 4.1 状态机与总体链路

```
pay_wallet_user_win_prize: status=0(未领取) ──领取成功──▶ status=1(已领取, user_id+claim_time 回填)

登记(后台 /add) ──▶ 手机号已注册 ──是──▶ 立即入账（一次一条）
        │                        └─否──▶ 挂起等待(status=0)
        │                                    │
        │                     ┌──────────────┼───────────────────┐
        │              定时任务扫描        App 主动触发        活动页领取
        │        (PayWalletUserWinPrize  (/syncPayWallet)   (/userWinPrize
        │         SyncJob, Quartz)                          ?activityMobile=)
        └────────────────────────────────────────────────────────┘
                                        │
                                        ▼
                    userPayWalletByPhone()：标记 status=1 → 变更钱包余额 → 写钱包流水
```

### 4.2 登记阶段：`createPayWalletUserWinPrize`（后台 `/add`）

1. `validateAddReqVO`：prizePrice 非空非 0 且在 ±100000 内；remark ≤10 字、operator ≤5 字；`parseMobileSet` 校验每个手机号为 11 位 `1\d{10}`，且**批内不允许重复**（`PAY_WALLET_USER_WIN_PRIZE_MOBILE_DUPLICATE`）。
2. 逐手机号插入一条 `status=0` 记录；同时 `memberUserApi.getUserByMobile(mobile)` 尝试回填 `user_id`。
3. 若该手机号已有注册会员 → 立即调用 `userPayWalletByPhone(userId, mobile, isMarketing=false)` **即时入账一条**（`limit 1`，正常场景即刚插入的这条）。
4. 若未注册 → 记录保持 `status=0`，等待 4.3 的触发路径。

### 4.3 到账触发（三条路径，全部收敛到 `userPayWalletByPhone`）

| 路径 | 触发方 | 逻辑 | 领取粒度 |
| --- | --- | --- | --- |
| ① 定时任务 | `PayWalletUserWinPrizeSyncJob`（Quartz `JobHandler` + `@TenantJob` 租户隔离）→ `scanAndSyncPayWallet()` | 全量扫 `status=0 and deleted=0`，按 mobile 去重；逐个手机号 `getUserByMobile`，**已注册才处理**，未注册继续挂起 | 每手机号一次调用领取 **1 条**（`limit 1`）；多条积压时随多次执行逐步消化 |
| ② App 主动触发 | `GET /app-api/pay/wallet/winPrize/syncPayWallet` | 直接调同一个 `scanAndSyncPayWallet()` | 同① |
| ③ 活动页领取 | `GET /app-api/pay/wallet/winPrize/userWinPrize?activityMobile=xxx` → `getPayWallet(activityMobile)` | 见下方判定树 | 一次领取该手机号**全部**待领记录（`isMarketing=true`，bizId 记 `"0"`） |

`getPayWallet` 的判定树（`PayWalletUserWinPrizeDOServiceImpl.getPayWallet`）：

```
入口（需登录，Redis checkTip：同 IP 2 秒内重复请求直接报"点击过快"）
│
├─ 当前用户已领过任意礼金（按 user_id 查到记录）
│    → 直接返回 isClaimed=true + 钱包余额
│
├─ 携带 activityMobile（参赛登记入口）
│    ├─ 该手机号已被某会员绑定
│    │    ├─ 绑定者=当前用户 → 按该手机号一次性领取全部待领礼金
│    │    └─ 绑定者=他人    → 不处理（不展示）
│    └─ 该手机号无主
│         ├─ 当前用户也无手机号 → 先 memberUserApi.updateUserMobile 绑定手机号
│         │                       （内部可能触发账号合并，见 auth-mobile.md 2.4），再领取
│         └─ 当前用户已有其它手机号 → 冲突，不处理
│
└─ 未携带 activityMobile（小程序入口）
     ├─ 当前用户无手机号 → 返回空（引导绑定）
     └─ 当前用户有手机号 → 按本人手机号一次性领取全部待领礼金
```

### 4.4 入账动作：`userPayWalletByPhone(userId, mobile, isMarketing)`

1. 查询该手机号 `status=0 and deleted=0` 的待领记录（marketing=全部；非 marketing=`limit 1`）。
2. **无记录** → 直接返回（isClaimed=false）。
3. **有记录** → 逐条回填 `user_id / status=1 / claim_time`，并求和 `sum(prize_price)`。
4. `payWalletService.getOrCreateWallet(userId, MEMBER)`：钱包不存在则自动创建（Redis 分布式锁防并发重复建）。
5. 余额变更（两条分支）：
   - `sum > 0`（正礼金）：`addWalletBalance(walletId, bizId, RECHARGE, sum)`
     - SQL：`balance = balance + sum, total_recharge = total_recharge + sum`（`PayWalletMapper.updateWhenRecharge`）；
     - 写 `pay_wallet_transaction` 流水：`price=+sum`、`bizType=1(充值)`、`title=充值`、`bizId=礼金记录 id`（marketing 批量领取时为 `"0"`）。
   - `sum < 0`（负礼金=扣减）：先 `freezePrice(|sum|)`（`balance -= x, freeze_price += x`，CAS `balance>=x` 防透支），再 `reduceWalletBalance(RECHARGE_REFUND, |sum|)`（`freeze_price -= x, total_recharge -= x`，CAS）并写 `-|sum|` 流水（`bizType=2 礼金扣减`）。净效果：余额减 |sum|、冻结额还原、累计充值额回退。
6. 返回最新余额与 `isClaimed=true`。

### 4.5 端到端时序（未注册用户的典型到账）

```
运营               yudao-server                                   用户(小程序)
 │ POST /admin-api/pay/wallet-user-win-prize/add                    │
 │   {mobile:"138xxxx", prizePrice:8800, remark, operator}          │
 │──────────▶ 插入 status=0 记录（getUserByMobile=null，挂起）        │
 │                                                                  │
 │                                                                  │ 用户注册/登录（手机号=138xxxx，
 │                                                                  │ 参见 auth-mobile.md）
 │ [Quartz 定时任务 / 用户 syncPayWallet / 活动页 userWinPrize]      │
 │──────────▶ getUserByMobile 命中用户                               │
 │            标记 status=1 + user_id + claim_time                  │
 │            getOrCreateWallet → pay_wallet                        │
 │            addWalletBalance(RECHARGE, 8800)                      │
 │            写 pay_wallet_transaction(+8800, 充值)                 │
 │                                                  GET /app-api/pay/wallet/get
 │                                                  ◀── balance 已含礼金 8800 分
```

## 5. 防重与幂等设计

| 机制 | 位置 | 说明 |
| --- | --- | --- |
| Redis 点击防抖 | `checkTip`（getPayWallet 入口） | `yudao:pay:wallet:user:win:prize:{ip}` 2 秒内重复请求抛 `1_010_000_001 点击过快` |
| 状态机 | `status 0→1` | 已领取记录不会再被扫描/领取；查询一律带 `status=0` 条件 |
| 批内去重 | `parseMobileSet` | 同一批 add 中重复手机号直接拒绝 |
| 逻辑删除过滤 | 查询条件带 `deleted=0` | — |
| 钱包 CAS 更新 | `PayWalletMapper` 各 update 带 `ge(balance/freeze_price, price)` 条件 | 余额不足时更新行数为 0 → 抛 `WALLET_BALANCE_NOT_ENOUGH` |

> 注意：`userPayWalletByPhone` 的"查待领记录→标记→入账"不是对同一记录加锁的原子操作，极端并发下（如用户触发与定时任务同时领取同一手机号）依赖 status 条件查询降低重复入账概率，事务内未对记录行加锁（`for update`）。

## 6. 错误码（`yudao-module-pay-api/.../enums/ErrorCodeConstants.java`）

| 错误码 | 含义 |
| --- | --- |
| 1_010_000_001 | 点击过快，稍后再试 |
| 1_010_000_002 | 礼金金额无效（非 0 且 ±100000 分内） |
| 1_010_000_003 | 手机号格式不正确（11 位且 1 开头） |
| 1_010_000_004 | 备注不能超过 10 个字 |
| 1_010_000_005 | 操作人不能超过 5 个字 |
| 1_010_000_006 | 同一批手机号不能重复 |

## 7. 与普通钱包充值的区别

| 维度 | 礼金（本模块） | 普通充值（`pay_wallet_recharge`） |
| --- | --- | --- |
| 发起来源 | 管理后台按手机号登记 | 用户 App 下单支付 |
| 支付流程 | **无支付单**，服务端直接调 `addWalletBalance` | 创建充值记录 → 微信/支付宝等支付单 → 支付回调 `updateWalletRechargePaid` → 入账 |
| 入账 bizId | 礼金记录 id（批量领取时 "0"） | `pay_wallet_recharge` 的支付单/充值单 id |
| 到账时机 | 即时（已注册）/ 定时任务或用户触发（未注册） | 支付成功回调即到账 |
| 负数支持 | 支持（礼金扣减：冻结+扣减） | 仅正向，退款走 `RECHARGE_REFUND` 的钱包退款流程 |

## 8. 关键源码索引

| 内容 | 路径（相对 `yudao-module-pay/yudao-module-pay-biz/src/main/java/cn/iocoder/yudao/module/pay/`） |
| --- | --- |
| 后台礼金接口 | `controller/admin/wallet/PayWalletUserWinPrizeController.java` |
| App 礼金接口 | `controller/app/wallet/AppPayWalletUserWinPrizeController.java` |
| 礼金服务（登记/扫描/领取） | `service/wallet/PayWalletUserWinPrizeDOServiceImpl.java` |
| 礼金 DO / Mapper | `dal/dataobject/wallet/PayWalletUserWinPrizeDO.java`、`dal/mysql/wallet/PayWalletUserWinPrizeMapper.java` |
| 定时任务 | `job/wallet/PayWalletUserWinPrizeSyncJob.java` |
| 钱包余额服务 | `service/wallet/PayWalletServiceImpl.java`（addWalletBalance/reduceWalletBalance/freezePrice/getOrCreateWallet） |
| 钱包余额 SQL | `dal/mysql/wallet/PayWalletMapper.java` |
| 业务类型枚举 | `yudao-module-pay-api/.../enums/wallet/PayWalletBizTypeEnum.java` |
| 错误码 | `yudao-module-pay-api/.../enums/ErrorCodeConstants.java` |
