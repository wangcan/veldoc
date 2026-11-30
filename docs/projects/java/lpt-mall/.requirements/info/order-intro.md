# pay_order 与 trade_order 表分析

> 分析对象：测试环境中的 `pay_order`（支付订单）与 `trade_order`（交易订单）两张表。
> 分析依据：当前代码库（分支 `dev-prize`）中的 DO 定义、Service/Controller/Job 源码与配置文件，**未连接任何数据库**（遵守项目红线）。
> 其中包含本仓库相对芋道官方源码新增的定制字段（对公转账、会员等级、聚水潭推送等），均已标注。

---

## 一、pay_order 支付订单表

对应 DO：`yudao-module-pay/yudao-module-pay-biz/src/main/java/cn/iocoder/yudao/module/pay/dal/dataobject/order/PayOrderDO.java`

`pay_order` 是**支付中心**的统一支付单表。它不属于任何业务（商城、会员、钱包充值），而是抽象出"一笔需要支付的钱"：业务方（如交易订单）通过 `PayOrderApi` 在支付中心创建支付单，用户选择支付渠道完成支付，支付中心再通过异步回调把支付结果通知回业务方。

### 1.1 字段清单

#### 基础 / 应用 / 渠道字段

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `id` | bigint | 订单编号，数据库自增，主键 |
| `app_id` | bigint | 应用编号，关联 `pay_app.id`（如商城应用 app-id=100）。支付单按应用隔离，回调地址也从应用配置读取 |
| `channel_id` | bigint | 渠道编号，关联 `pay_channel.id`。提交支付（选定渠道）时回填；支付成功回调时更新为成功的那一笔 |
| `channel_code` | varchar | 渠道编码，枚举 `PayChannelEnum`，如 `wx_lite`（微信小程序）、`wx_app`（微信 App）、`alipay_app`（支付宝 App）、`mock`（模拟支付）、`wallet`（礼金支付，**定制**）、`bank_corporate_transfer`（银行对公转账，**定制**）、`zhifubao_corporate_transfer`（支付宝对公转账，**定制**） |
| `merchant_order_id` | varchar | **商户订单编号**，即业务方订单号（trade_order 的 `id` 字符串形式）。与 `app_id` 组合唯一，用于幂等：同一业务订单重复创建支付单时直接返回已有支付单 |
| `subject` | varchar | 商品标题（取订单项第一个 SPU 名称，截断到 32 位），调起第三方支付时展示 |
| `body` | varchar | 商品描述信息，当前实现与 subject 相同 |
| `notify_url` | varchar | 异步通知地址，创建时从 `pay_app.order_notify_url` 冗余（如商城的 `/app-api/trade/order/update-paid`） |

#### 订单金额 / 状态字段

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `price` | int | 支付金额，单位：**分**。等于交易订单的 `pay_price`，支付成功回调时会校验金额一致 |
| `channel_fee_rate` | double | 渠道手续费率（百分比），冗余 `pay_channel.fee_rate`，支付成功时写入 |
| `channel_fee_price` | int | 渠道手续费金额（分），支付成功时按费率计算写入 |
| `status` | tinyint | 支付状态，枚举 `PayOrderStatusEnum`：0=未支付、10=支付成功、20=已退款（全部退款后仍为该状态）、30=支付关闭 |
| `user_ip` | varchar | 用户发起支付时的 IP |
| `expire_time` | datetime | 订单失效时间（交易订单创建支付单时 = 下单时间 + `yudao.trade.order.pay-expire-time`，默认 2h）。`PayOrderExpireJob` 定时把超时未支付的支付单置为"支付关闭" |
| `success_time` | datetime | 支付成功时间，回调时写入 |
| `extension_id` | bigint | 支付成功的那笔"支付拓展单"编号，关联 `pay_order_extension.id` |
| `no` | varchar | 支付成功的外部订单号，即成功拓展单的 `no`（一次提交支付生成一笔拓展单；重复提交会生成多笔，此字段指向最终成功的那笔） |

#### 退款 / 渠道回执字段

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `refund_price` | int | 累计退款总金额（分）。每次退款成功后累加；累加值不允许超过 `price`，此时状态改为 20=已退款 |
| `channel_user_id` | varchar | 渠道用户编号（如微信 openid、支付宝账号），回调时写入 |
| `channel_order_no` | varchar | 渠道订单号（第三方支付平台的交易号，如微信 transaction_id），回调时写入 |

#### 定制字段（本仓库新增）

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `transfer_money_pic` | varchar | 对公转账凭证截图。用户线下转账后上传，管理端审核绑定（`PayOrderApi.updateTransferMoneyPic`），配合 `channel_code = bank_corporate_transfer` 使用 |
| `member_level_name_at_order` | varchar | 用户下单时的会员等级名称（非会员记为"下单时非会员"），用于后续营销/结算追溯。由 `createOrder(userId, reqDTO)` 重载创建时写入 |

以下为 DO 中 `@TableField(exist = false)` 的**非表字段**（仅查询展示用，数据库中不存在）：

| 字段 | 说明 |
| --- | --- |
| `userTagNames` | 用户标签名列表，管理端分页/导出时关联会员模块拼装 |
| `userId` | 用户编号，同上拼装 |
| `userCreateTime` | 用户注册时间，同上拼装 |

#### 框架公共字段（BaseDO）

`pay_order` 继承 `BaseDO`，包含 `creator`、`create_time`、`updater`、`update_time`、`deleted`（逻辑删除）审计字段，由 MyBatis-Plus 自动填充。建表参考脚本（`sql/postgresql/ruoyi-vue-pro.sql`）中 `pay_order` 含 `tenant_id` 列，租户过滤由 `yudao-spring-boot-starter-biz-tenant` 的 SQL 拦截器按租户上下文自动拼接。

### 1.2 pay_order 相关业务模块（yudao-module-pay）

支付模块拆分为 `yudao-module-pay-api`（跨模块接口 + DTO）与 `yudao-module-pay-biz`（实现），核心包结构：

| 层 | 类 | 职责 |
| --- | --- | --- |
| Controller(admin) | `PayOrderController` | 支付单管理：`/get` 详情、`/get-detail` 详情（含拓展单）、`/submit` 提交支付、`/page` 分页、`/export-excel` 导出 |
| Controller(app) | `AppPayOrderController` | 用户端：`/get` 获取支付单（用于收银台展示）、`/submit` 提交支付（返回拉起三方支付的参数） |
| Service | `PayOrderService(Impl)` | 核心状态机，见下文 |
| dal | `PayOrderMapper`、`PayOrderExtensionDO/Mapper`、`PayAppDO`、`PayChannelDO` | 支付单、支付拓展单、应用、渠道 |
| job | `PayOrderExpireJob`、`PayOrderSyncJob`、`PayNotifyJob`、`PayRefundSyncJob` | 超时关单、主动轮询渠道对账、异步回调业务方、退款轮询 |
| api | `PayOrderApi(Impl)`、`PayRefundApi`、`PayTransferApi`、`PubPayApi` | 供商城（trade）、会员等模块调用的跨模块 API |

#### PayOrderService 核心流程（状态机）

```
业务方(交易订单)                支付中心(pay_order)                    第三方渠道(微信/支付宝/对公)
     |                                |                                      |
     |-- createOrder(merchantOrderId) |                                      |
     |          创建 status=0 未支付    |<-- 幂等: app_id+merchant_order_id 已存在则直接返回已有单
     |                                |                                      |
     |-- submitOrder(id, channelCode) |-- 插入 pay_order_extension(生成 no) -->|
     |                                |   调用渠道统一下单，返回拉起支付参数      |
     |                                |                                      |
     |                                |<---------------- 支付成功异步回调 ---------|
     |                                | notifyOrder:                          |
     |                                |  1. 拓展单置成功(记录 channel_notify_data)
     |                                |  2. pay_order 置 status=10，回填渠道字段  |
     |                                |  3. 生成 pay_notify_task              |
     |                                |                                      |
     |<-- PayNotifyJob 定时 HTTP 回调 notify_url (update-paid) --|          |
     |                                |                                      |
     |-- 退款 createRefund(经 PayRefundApi) --> pay_refund --> 渠道退款 ---->|
     |                                |<-- 退款成功回调: refund_price 累加，    |
     |                                |    status=20 已退款, 生成退款通知任务 -->|
```

- **创建**：`createOrder` 校验应用合法 → 按 `appId + merchantOrderId` 幂等查询 → 插入 `status=0、refundPrice=0`，`notifyUrl` 取应用配置。定制重载 `createOrder(userId, reqDTO)` 额外记录下单时会员等级；`createPointActivityOrder`（积分活动 0 元单）直接创建 `status=10` 的已支付单。
- **提交支付**：`submitOrder` 校验可提交（状态 0 且未过期）→ 插入拓展单（生成支付流水号 no）→ 非对公转账调用第三方统一下单（`outTradeNo` 使用拓展单 no，**不是** `pay_order.id`）→ 返回 displayMode/displayContent 拉起支付参数；对公转账不调用第三方，仅回填支付单渠道信息。
- **回调**：`notifyOrder` 根据回调状态走成功/关闭分支；成功时更新拓展单 → 更新支付单（CAS：仅 WAITING 可更新，防重复回调）→ 生成 `PayNotifyTask`，由 `PayNotifyJob` 异步 HTTP 回调业务方 `notifyUrl`，失败按次数重试并记录 `pay_notify_log`。
- **退款联动**：`updateOrderRefundPrice` 累加 `refundPrice` 并把状态置为 20=已退款（全部退款仍为 REFUND，不会变 CLOSED）。
- **关单/对账**：`PayOrderExpireJob` 将超时未支付单置 30=支付关闭；`PayOrderSyncJob` 主动向渠道轮询"本地未支付但渠道可能已支付"的单，做兜底对账（`syncOrder` 成功后同样走通知流程）。

---

## 二、trade_order 交易订单表

对应 DO：`yudao-module-mall/yudao-module-trade-biz/src/main/java/cn/iocoder/yudao/module/trade/dal/dataobject/order/TradeOrderDO.java`

`trade_order` 是**商城交易主订单表**，记录用户"买什么、多少钱、寄到哪、履约到哪一步"，同时冗余了支付、营销、售后、物流（含聚水潭对接）信息。一个交易订单对应多个订单项 `trade_order_item`（金额分摊、售后状态在订单项上），本身通过 `pay_order_id` 关联唯一一张支付单。

### 2.1 字段清单

#### 订单基本信息

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `id` | bigint | 订单编号，主键自增。**即支付单的 merchant_order_id** |
| `no` | varchar | 订单流水号（展示用，如 1146347329394184195），区别于主键 id |
| `type` | tinyint | 订单类型，枚举 `TradeOrderTypeEnum`：0=普通、1=秒杀、2=砍价、3=拼团、4=积分 |
| `terminal` | tinyint | 订单来源终端，枚举 `TerminalEnum`（小程序/H5/App 等） |
| `login_flag` | tinyint | 购买端标识（**定制**），枚举 `UserLoginFlagEnum`，区分小程序等登录购买渠道 |
| `user_id` | bigint | 用户编号，关联 `member_user.id` |
| `user_ip` | varchar | 下单用户 IP |
| `user_remark` | varchar | 用户下单备注 |
| `status` | tinyint | 订单状态，枚举 `TradeOrderStatusEnum`：0=待支付、10=待发货、20=已发货、30=已完成、40=已取消、50=已经转账待审核（**定制**，对公转账） |
| `product_count` | int | 购买的商品总数量 |
| `finish_time` | datetime | 订单完成时间（确认收货/自动收货后） |
| `cancel_time` | datetime | 订单取消时间 |
| `cancel_type` | tinyint | 取消类型，枚举 `TradeOrderCancelTypeEnum`：10=超时未支付、20=退款关闭、30=买家取消 |
| `remark` | varchar | 商家备注（管理端） |
| `comment_status` | bit | 是否已评价 |
| `brokerage_user_id` | bigint | 推广人编号（分销），关联 `member_user.id`，支付成功后按分销关系回填 |

#### 价格 + 支付基本信息

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `pay_order_id` | bigint | **支付订单编号，关联 `pay_order.id`，两表核心关联字段**。下单时调用 `PayOrderApi.createOrder` 后回填 |
| `pay_status` | bit | 是否已支付。支付回调成功后置 true |
| `pay_time` | datetime | 付款时间 |
| `pay_channel_code` | varchar | 支付渠道编码（支付成功回调时从支付单冗余，如 `wx_lite`） |
| `total_price` | int | 商品原价合计（分）= Σ(订单项 price × count) |
| `discount_price` | int | 优惠金额（分），促销活动优惠（限时折扣满减等） |
| `delivery_price` | int | 运费金额（分） |
| `adjust_price` | int | 订单调价（分），管理端改价，正加负减 |
| `pay_price` | int | **应付金额（分）= total - coupon - point - discount + delivery + adjust - vip**，即创建支付单时的金额（金额校验基准） |

#### 收件 + 物流基本信息

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `delivery_type` | tinyint | 配送方式，枚举 `DeliveryTypeEnum`：1=快递发货、2=用户自提 |
| `logistics_id` | bigint | 发货物流公司编号，关联 `delivery_express.id`；无需发货时为 0（`LOGISTICS_ID_NULL` 常量） |
| `logistics_no` | varchar | 发货物流单号；无需发货为 "" |
| `delivery_time` | datetime | 发货时间 |
| `receive_time` | datetime | 收货时间 |
| `receiver_name` / `receiver_mobile` | varchar | 收件人姓名 / 手机 |
| `receiver_area_id` | int | 收件人地区编号（省市区编码） |
| `receiver_detail_address` | varchar | 收件人详细地址 |
| `pick_up_store_id` | bigint | 自提门店编号，关联 `delivery_pick_up_store.id` |
| `pick_up_verify_code` | varchar | 自提核销码 |

#### 售后基本信息

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `refund_status` | tinyint | 售后状态，枚举 `TradeOrderRefundStatusEnum`：0=未退款、10=部分退款、20=全部退款 |
| `refund_price` | int | 累计退款金额（分）。注意不冲减 `pay_price`，订单实际收入 = pay_price - refund_price |

#### 营销基本信息

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `coupon_id` | bigint | 使用的优惠券编号 |
| `coupon_price` | int | 优惠券减免金额（分） |
| `use_point` | int | 使用的积分（下单抵扣） |
| `point_price` | int | 积分抵扣金额（分） |
| `give_point` | int | 赠送的积分（支付成功后赠送） |
| `refund_point` | int | 退还的使用积分 |
| `vip_price` | int | VIP 会员减免金额（分，**定制**） |
| `seckill_activity_id` | bigint | 秒杀活动编号 |
| `bargain_activity_id` / `bargain_record_id` | bigint | 砍价活动 / 砍价记录编号 |
| `combination_activity_id` / `combination_head_id` / `combination_record_id` | bigint | 拼团活动 / 团长 / 拼团记录编号 |
| `point_activity_id` | bigint | 积分活动编号（**定制**，关联 `promotion_point_activity`） |

#### 聚水潭 / 履约定制字段（本仓库新增）

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `push_status` | tinyint | 订单推送聚水潭状态：1=推送成功、-1=推送失败 |
| `push_result` | varchar | 聚水潭推送返回结果 |
| `push_time` | datetime | 推送时间 |
| `push_retry_times` | int | 推送重试次数 |
| `jushuitan_so_id` | varchar | 聚水潭销售单号（so_id） |
| `jushuitan_order_cancel_result` | varchar | 取消聚水潭订单的返回结果 |
| `order_query_status` | tinyint | 聚水潭订单查询状态：-1=查询失败、1=查询成功未返回物流单号、2=查询成功且返回物流单号 |
| `order_query_times` | int | 查询订单次数（多次查询不一定获取到物流单号） |
| `order_query_fail_retry_times` | int | 查询失败重试次数，超过 5 次不再查询 |
| `order_query_fail_result` | varchar | 查询失败原因 |
| `wechat_push_status` | tinyint | 微信物流推送状态：1=成功 |
| `wechat_push_result_body` | varchar | 微信物流推送返回报文 |

以下为 DO 中 `@TableField(exist = false)` 的**非表字段**：

| 字段 | 说明 |
| --- | --- |
| `transfer_money_pic` | 对公转账凭证图，查询时从 `pay_order.transfer_money_pic` 冗余拼装 |
| `public_pay` | 是否对公转账，查询时按支付单 `channel_code` 判断（`PayOrderApi.isPublicPay`）拼装 |

#### 框架公共字段（BaseDO）

同 `pay_order`，继承 `BaseDO` 审计字段。

### 2.2 trade_order 相关业务模块（yudao-module-mall / yudao-module-trade）

商城模块拆分为 `yudao-module-trade-api`（跨模块接口 + DTO）与 `yudao-module-trade-biz`（实现）。与 trade_order 直接相关的代码：

| 层 | 类 | 职责 |
| --- | --- | --- |
| Controller(app) | `AppTradeOrderController` | 用户端：`/settlement` 结算预览、`/create` 下单（普通/积分活动 `pointActivityCreate`）、`/get-detail` 详情、`/page` 分页、`/receive` 确认收货、`/cancel` 取消、`/delete` 删除、`/update-paid`（**支付回调入口**，供支付中心通知）等 |
| Controller(admin) | `TradeOrderController` | 管理端：`/page` 分页、`/summary` 统计、`/get-detail` 详情、`/delivery` 发货、`/update-remark` 备注、`/update-price` 调价、`/update-address` 改地址、`/pick-up-*` 自提核销、`/updateStatus` 对公转账审核置为已支付（**定制**）等 |
| Service | `TradeOrderUpdateService(Impl)` | **订单写状态机**：下单、支付回调、发货、收货、取消、售后联动、调价、核销、评价 |
| Service | `TradeOrderQueryService(Impl)` | 订单读：分页/详情/计数，跨模块拼装会员、商品、物流、支付单（对公凭证图、是否对公转账）信息 |
| Service | `JushuitanOrderService(Impl)` | **定制**：订单/地址推送聚水潭、聚水潭实时库存、物流单号回查 |
| Service | `TradeOrderLogService(Impl)` | 订单操作日志（`trade_order_log`，`@TradeOrderLog` 注解解耦记录） |
| Service | handler 包（`TradeOrderHandler` 十一个实现） | 订单事件扩展点：支付成功/取消/售后时联动 SKU 库存（`TradeProductSkuOrderHandler`）、销量（`TradeSpuSaleCountHandler`）、优惠券（`TradeCouponOrderHandler`）、积分（`TradeMemberPointOrderHandler`）、分销佣金（`TradeBrokerageOrderHandler`）、秒杀/砍价/拼团/积分活动各自 handler |
| Service | `AfterSaleService(Impl)`（aftersale 包） | 售后退款：创建售后单向支付中心发起退款（`PayRefundApi`），退款成功回调更新订单项与订单 `refund_status`/`refund_price` |
| dal | `TradeOrderMapper`、`TradeOrderItemDO/Mapper` | 主订单 + 订单项 |
| job | `TradeOrderAutoCancelJob`（超时未支付自动取消）、`TradeOrderAutoReceiveJob`（超时自动收货）、`TradeOrderAutoCommentJob`（超时自动评价）、`JushuitanOrderPushJob` / `JushuitanOrderDetailQueryJob`（聚水潭推送与物流回查，**定制**）、`OrderSendMsgJob` 等 |
| 配置 | `TradeOrderProperties`（`yudao.trade.order.*`） | `app-id: 100`（支付应用编号）、`pay-expire-time: 2h`、`receive-expire-time: 14d`、`comment-expire-time: 7d` |

#### TradeOrderUpdateService 核心流程（订单状态机）

```
待支付(0) --支付回调--> 待发货(10) --管理员发货--> 已发货(20) --用户确认收货/自动收货--> 已完成(30)
   |                        |
   |--超时(2h)/买家取消--> 已取消(40)   |--售后退款成功(全部退款)--> 已取消(40, cancelType=20)
   |
   |--对公转账: 用户上传凭证, 50(已经转账待审核) --管理端审核--> 待发货(10)
```

- **下单**：`createOrder` 价格计算（价格促销、优惠券、积分、VIP 抵扣）→ 生成主单 + 订单项 → `afterCreateTradeOrder` 中 `createPayOrder` 调 `PayOrderApi.createOrder` 创建支付单并回填 `pay_order_id`。
- **支付成功**：`updateOrderPaid(id, payOrderId)`（由 `/update-paid` 回调触发）：`validateOrderPayable` 五重校验（订单存在、未支付、payOrderId 匹配、支付单状态为成功、金额一致且 merchantOrderId 匹配）→ 订单置 10=待发货、`pay_status=true`、`pay_time`、`pay_channel_code` → 触发各 `TradeOrderHandler.afterPayOrder`（扣库存、记佣金、发积分等）→ 记录订单日志。
- **对公转账（定制）**：`updateOrderPaidForCorporateTransfer` / 管理端 `updateStatus` 审核把支付单置成功后走同样逻辑；`transferMoneyPicBind` 把凭证图绑定到支付单。
- **取消**：`cancelOrderByMember/System`（超时未支付）/`cancelOrderByAfterSale`（全部退款后取消，`refund_price`、`refund_status` 同步更新）。
- **调价**：`updateOrderPrice` 改 `adjust_price` 并调 `PayOrderApi.updatePayOrderPrice` **同步修改支付单金额**，保证两表金额一致。

---

## 三、pay_order 与 trade_order 的业务逻辑关系

### 3.1 数据关联

```
trade_order                          pay_order                     pay_order_extension
┌──────────────┐   pay_order_id  ┌──────────────────┐    id   ┌────────────────────┐
│ id (=商户单号)│ ──────────────> │ id               │ <─────  │ order_id           │
│ pay_order_id │                 │ app_id=100       │         │ no (支付流水号→三方 │
│ pay_status   │                 │ merchant_order_id│          │     out_trade_no)  │
│ pay_time     │                 │   = trade_order.id│         │ channel_* 回执     │
│ pay_channel_code              │ price = pay_price│         └────────────────────┘
│ pay_price ──────────────────> │ status           │                    │ 成功一笔回填
└──────────────┘                 │ extension_id/no  │ <──────────────────┘
                                 │ refund_price     │
                                 └──────────────────┘
          trade_order.id ──────(1:1, 幂等键 app_id+merchant_order_id)──────> pay_order
```

**核心关联字段**：

| trade_order 字段 | pay_order 字段 | 关系 |
| --- | --- | --- |
| `pay_order_id` | `id` | 逻辑外键，一笔交易订单对应一张支付单（1:1） |
| `id`（字符串） | `merchant_order_id` | 反向关联 + 幂等键（与 `app_id` 组合唯一），回调时双向校验 |
| `pay_price` | `price` | 金额一致性校验（回调时强校验；改价时双向同步） |
| `pay_status` / `pay_time` / `pay_channel_code` | `status=10` / `success_time` / `channel_code` | 支付成功信息从支付单冗余到交易单（冗余存储，避免联查） |
| `refund_price` / `refund_status` | `refund_price` / `status=20` | 退款累计金额两侧各自维护，售后流程联动 |

### 3.2 两表职责分工

- **trade_order（业务层）**：关心"这单生意"——商品、价格构成、收货人、履约（发货/收货）、营销活动、售后、聚水潭履约推送。面向商城业务。
- **pay_order（支付层）**：关心"这笔钱"——金额、支付渠道、渠道手续费、支付/退款状态、第三方回执。面向支付中心，被商城、会员钱包充值等多个业务复用。
- 两者解耦：trade 模块只通过 `yudao-module-pay-api` 的 `PayOrderApi`/`PayRefundApi` 交互（跨模块禁止直传 DO，传递 `PayOrderRespDTO` 等 DTO），不感知具体第三方支付差异。

### 3.3 完整交互时序（正向支付）

1. **下单**：用户 `/create` → trade 校验价格/库存 → 写 `trade_order`（status=0，计算 `pay_price`）→ `PayOrderApi.createOrder`（subject 取首个商品名、price=pay_price、merchantOrderId=订单 id、expireTime=下单+2h）→ 写 `pay_order`（status=0）→ 回填 `trade_order.pay_order_id`。
2. **收银台**：用户端 `/pay/order/get` + `/submit`（选定渠道）→ pay 插入 `pay_order_extension`（生成 no）→ 调第三方统一下单 → 返回拉起支付参数。
3. **渠道回调**：第三方异步通知支付中心（`/admin-api/pay/notify/order/100`，该 URL 已配置在租户 ignore-urls 中）→ 拓展单置成功 → `pay_order` 置 10=支付成功（CAS 防重）→ 生成 `pay_notify_task`。
4. **业务回调**：`PayNotifyJob` 异步 HTTP 调用 `pay_app.order_notify_url`（= `/app-api/trade/order/update-paid`）→ `updateOrderPaid` 五重校验（含金额一致、商户单号匹配）→ `trade_order` 置 10=待发货并冗余支付信息 → 执行库存/佣金/积分等 handler → 记订单日志。
5. **兜底**：渠道回调丢失时 `PayOrderSyncJob` 主动查渠道补齐支付状态；本地已支付但业务回调失败时，`pay_notify_task` 按重试次数再次通知。

### 3.4 逆向与异常流程联动

| 场景 | pay_order 侧 | trade_order 侧 |
| --- | --- | --- |
| 超时未支付 | `PayOrderExpireJob` 把支付单置 30=支付关闭 | `TradeOrderAutoCancelJob` 把交易单置 40=已取消（cancelType=10，同时恢复库存、退积分/优惠券） |
| 买家主动取消 | 支付单不动（未提交支付） | 置 40=已取消（cancelType=30） |
| 售后退款 | `AfterSaleService → PayRefundApi.createRefund` 生成 `pay_refund` → 渠道退款成功回调 → `pay_order.refund_price` 累加、状态置 20=已退款 → 生成退款通知任务 | 收到退款成功通知（`/admin-api/trade/after-sale/update-refunded`）→ 订单项售后状态更新、`trade_order.refund_price` 累加、`refund_status` 置部分/全部退款；全部退款时订单取消（cancelType=20） |
| 管理端改价 | `updatePayOrderPrice` 修改 `pay_order.price` | `updateOrderPrice` 修改 `adjust_price`，两侧金额保持一致 |
| 对公转账（定制） | `transfer_money_pic` 存凭证；管理端审核 `updateStatus` 置 10=支付成功 | 50=已经转账待审核 → 审核后走 `updateOrderPaidForCorporateTransfer` 置 10=待发货 |
| 积分活动 0 元单（定制） | `createPointActivityOrder` 直接创建 status=10 支付单 | 跳过真实支付直接进入已支付链路 |

### 3.5 状态映射对照

| trade_order.status（订单） | pay_order.status（支付） | 说明 |
| --- | --- | --- |
| 0 待支付 | 0 未支付 / 30 支付关闭 | 创建后等待支付；支付单关闭后由关单任务联动取消订单 |
| 50 已经转账待审核（定制） | 0 未支付（channelCode=对公） | 凭证已上传待人工审核 |
| 10 待发货 | 10 支付成功 | 支付回调成功后的稳态 |
| 20 已发货 / 30 已完成 | 10 支付成功 | 履约推进，支付单不再变化 |
| 40 已取消（退款关闭） | 20 已退款（有退款）/ 30 支付关闭（未支付） | 售后全部退款或未支付取消 |
| 部分退款期间 | 10 支付成功 → 20 已退款 | 注意：只要有退款发生，支付单即置 20；交易单按退款比例置部分/全部退款 |

> 说明：`pay_order.status=20（已退款）`只要发生过退款就会设置（见 `updateOrderRefundPrice`），与 `trade_order.refund_status` 的部分/全部退款粒度不同，对账时需以 `refund_price` 金额为准。

---

## 四、附：关键源码索引

| 主题 | 文件 |
| --- | --- |
| 支付单 DO | `yudao-module-pay/yudao-module-pay-biz/src/main/java/cn/iocoder/yudao/module/pay/dal/dataobject/order/PayOrderDO.java` |
| 支付单状态机 | `yudao-module-pay/yudao-module-pay-biz/src/main/java/cn/iocoder/yudao/module/pay/service/order/PayOrderServiceImpl.java`（createOrder/submitOrder/notifyOrder/updateOrderRefundPrice/expireOrder/syncOrder） |
| 支付状态枚举 | `yudao-module-pay/yudao-module-pay-api/src/main/java/cn/iocoder/yudao/module/pay/enums/order/PayOrderStatusEnum.java` |
| 支付渠道枚举 | `yudao-module-pay/yudao-spring-boot-starter-biz-pay/src/main/java/cn/iocoder/yudao/framework/pay/core/enums/channel/PayChannelEnum.java`（含 wallet 礼金、对公转账等定制渠道） |
| 支付跨模块 API | `yudao-module-pay/yudao-module-pay-api/src/main/java/cn/iocoder/yudao/module/pay/api/order/PayOrderApi.java` |
| 交易单 DO | `yudao-module-mall/yudao-module-trade-biz/src/main/java/cn/iocoder/yudao/module/trade/dal/dataobject/order/TradeOrderDO.java` |
| 交易单状态机 | `yudao-module-mall/yudao-module-trade-biz/src/main/java/cn/iocoder/yudao/module/trade/service/order/TradeOrderUpdateServiceImpl.java`（createPayOrder/updateOrderPaid/validateOrderPayable/cancelOrderByAfterSale/updateOrderPrice/transferMoneyPicBind） |
| 交易状态枚举 | `yudao-module-mall/yudao-module-trade-api/src/main/java/cn/iocoder/yudao/module/trade/enums/order/TradeOrderStatusEnum.java` |
| 下单转支付单字段映射 | `yudao-module-mall/yudao-module-trade-biz/src/main/java/cn/iocoder/yudao/module/trade/convert/order/TradeOrderConvert.java`（convert(order, orderItems, orderProperties)） |
| 支付回调入口（trade 侧） | `yudao-module-mall/yudao-module-trade-biz/src/main/java/cn/iocoder/yudao/module/trade/controller/app/order/AppTradeOrderController.java`（POST /update-paid） |
| 退款回调入口（trade 侧） | `yudao-module-mall/yudao-module-trade-biz/src/main/java/cn/iocoder/yudao/module/trade/controller/admin/aftersale/AfterSaleController.java`（POST /update-refunded） |
| 交易订单配置 | `yudao-server/src/main/resources/application.yaml`（`yudao.trade.order.*`：app-id=100、pay-expire-time=2h 等） |
