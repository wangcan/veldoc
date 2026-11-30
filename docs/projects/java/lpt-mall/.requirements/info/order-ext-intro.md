# pay_order 与 trade_order 的生成关系分析

> 需求：什么情况下会基于 pay_order 生成一条 trade_order 记录；什么情况下只有 pay_order 记录，不生成对应的 trade_order。
> 分析依据：当前代码库（分支 `dev-prize`）源码全量排查（全部插入点、全部 `PayOrderApi` 调用方），**未连接任何数据库**（遵守项目红线）。
> 姊妹篇：字段/模块/状态机详解见 `.requirements/info/order-intro.md`。

---

## 一、结论先行

**代码中不存在"基于 pay_order 生成 trade_order"的路径——两表的生成方向恰好相反：**

```
用户下单 → 写 trade_order（先）→ 由 trade_order 派生 pay_order（后）→ 支付 → 回调更新两表状态
```

`trade_order` 的插入点**全库仅 2 处**（`TradeOrderUpdateServiceImpl`）：

| 插入点 | 入口接口 | 说明 |
| --- | --- | --- |
| `createOrder`（`TradeOrderUpdateServiceImpl.java:312`） | `POST /app-api/trade/order/create` | 商城普通下单 |
| `pointActivityCreate`（`TradeOrderUpdateServiceImpl.java:367`） | `POST /app-api/trade/order/pointActivityCreate` | 积分活动下单 |

两者都是**用户主动下单的 HTTP 接口**触发，不存在由支付单（pay_order）反查/派生交易单（trade_order）的任何代码路径。支付成功回调（`updateOrderPaid`）只**更新**已存在的 trade_order，绝不新建。

因此该需求应理解为（数据视角）："一张 pay_order 什么情况下伴随有 trade_order、什么情况下没有"。答案由**创建该支付单的业务入口**决定，见下文。

---

## 二、pay_order 的全部生成入口（全库仅 3 个插入点）

`pay_order` 的插入全部集中在 `PayOrderServiceImpl`（`orderMapper.insert` 全库仅 3 处）：

| # | 方法 | 调用方（业务入口） | app_id | 业务单表 | 是否伴随 trade_order |
| --- | --- | --- | --- | --- | --- |
| 1 | `createOrder(userId, reqDTO)`（`PayOrderServiceImpl.java:237`） | `TradeOrderUpdateServiceImpl.createPayOrder`（`:479`）← 商城普通下单 | **100**（`yudao.trade.order.app-id`） | `trade_order`（先建） | ✅ **是** |
| 2 | `createPointActivityOrder(reqDTO)`（`PayOrderServiceImpl.java:273`） | `TradeOrderUpdateServiceImpl.createPointActivityPayOrder`（`:489`）← 积分活动下单 | **100** | `trade_order`（先建） | ✅ **是** |
| 3 | `createOrder(reqDTO)`（`PayOrderServiceImpl.java:203`） | ① `PayWalletRechargeServiceImpl.createWalletRecharge`（`:97`）← 钱包充值 | **8**（`WALLET_PAY_APP_ID` 常量） | `pay_wallet_recharge` | ❌ **否** |
|   |   | ② `PayDemoOrderServiceImpl.createDemoOrder`（`:91`）← 支付示例订单 | **7**（`PAY_APP_ID` 常量） | `pay_demo_order` | ❌ **否** |

除上表外**再无其它入口**：换货支付、积分换货支付（`orderReturnGoodsPay` / `orderPointExchangePay`）**直接调用第三方渠道下单，不落 pay_order 表**（详见第四节）；书法大赛获奖奖金入账直接操作钱包余额，也不产生支付单。

---

## 三、什么情况下 pay_order 与 trade_order 成对出现（1:1）

**唯一场景：商城下单**（普通下单 `create` / 积分活动下单 `pointActivityCreate`）。

### 3.1 成对创建的事务细节

```
TradeOrderUpdateServiceImpl.createOrder（@Transactional）
 ├─ 1. 价格计算（calculatePrice：促销/优惠券/积分/VIP 抵扣）
 ├─ 2. tradeOrderMapper.insert(order)          ← trade_order 先落库，获得自增 id
 ├─ 3. tradeOrderItemMapper.insertBatch(items)  ← 订单项
 └─ 4. afterCreateTradeOrder
      └─ createPayOrder
          ├─ TradeOrderConvert.convert：appId=100、merchantOrderId=order.id、
          │   subject=首个商品名(≤32字)、price=order.payPrice、expireTime=下单+2h
          ├─ payOrderApi.createOrder(userId, dto)  ← pay_order 后落库（同一事务，本地 Bean 调用）
          │   幂等：app_id + merchant_order_id 已存在则直接返回旧支付单 id
          └─ tradeOrderMapper.updateById(回填 pay_order_id)
```

要点：

1. **原子性**：`payOrderApi` 在单体应用内是本地 Bean 调用，加入同一事务。trade_order 与 pay_order（含订单项）要么同时写入、要么同时回滚，**不会产生"有 pay_order 无 trade_order"的孤儿数据**（商城应用内）。
2. **严格 1:1**：幂等键 `app_id(100) + merchant_order_id(=trade_order.id)` 保证同一交易单只会有一张支付单；改价（`updateOrderPrice`）是**修改**现有支付单金额（`PayOrderApi.updatePayOrderPrice`），不新建；取消/超时也不新建。
3. **所有支付形态都成对**，与支付方式无关：
   - 0 元积分活动单：`createPointActivityOrder` 直接创建 `status=10`（已支付）的支付单，仍与 trade_order 成对；
   - 对公转账单：支付单 `status=0` 等待线下转账 + 管理端审核，仍成对；
   - 礼金（wallet 渠道）、模拟（mock 渠道）支付：只是渠道不同，两表关系不变。
4. **支付成功只更新、不新建**：渠道回调 → pay_order 置 10=支付成功 → `PayNotifyJob` 回调 `/app-api/trade/order/update-paid` → `updateOrderPaid` 五重校验后把 trade_order 置 10=待发货（校验项就包括 `payOrderId` 与 `merchantOrderId` 的双向匹配，见 `validateOrderPayable`，`TradeOrderUpdateServiceImpl.java:565`）。

### 3.2 数据视角：如何判定一张 pay_order 有没有对应 trade_order

| 判定条件 | 结果 |
| --- | --- |
| `app_id = 100` 且 `merchant_order_id`（数字）能在 `trade_order.id` 中找到 | 有对应 trade_order（正常商城单） |
| `app_id = 100` 但 `merchant_order_id` 在 trade_order 中查不到 | 极罕见：trade_order 已被用户**逻辑删除**（`deleteOrder` 仅允许删除"已取消"订单，置 `deleted=1`；pay_order 不删，仍物理存在。排查时需带 `deleted` 条件查询） |
| `app_id = 8` | 钱包充值单，对应 `pay_wallet_recharge`（其 `pay_order_id` 反向关联） |
| `app_id = 7` | 支付示例订单，对应 `pay_demo_order` |

---

## 四、什么情况下只有 pay_order 记录、不生成 trade_order

### 4.1 钱包余额充值（app_id = 8）——生产中的主要来源

- 入口：`POST /app-api/pay/wallet-recharge/create`（`AppPayWalletRechargeController` → `PayWalletRechargeServiceImpl.createWalletRecharge`）。
- 流程：先插 `pay_wallet_recharge`（充值套餐或自定义金额，含赠送金额）→ `createOrder` 创建 pay_order（`merchant_order_id = 充值记录 id`、subject="钱包余额充值"、2h 过期）→ 回填充值记录的 `pay_order_id`。
- 支付成功回调后走 `PayWalletRechargeController POST /update-paid` → 给 `pay_wallet` 加余额、记 `pay_wallet_transaction` 流水。**全程不涉及 trade_order**。

### 4.2 支付示例订单 demo（app_id = 7）——仅开发联调

- 入口：管理端 `PayDemoOrderController POST /pay/demo-order/create`（`PayDemoOrderServiceImpl.createDemoOrder`）。
- 用于演示/联调支付中心（`pay_demo_order` 表），生产环境一般不产生数据。**不涉及 trade_order**。

### 4.3 既不产生 pay_order 也不产生 trade_order 的支付（对账盲区提醒）

以下两类**真实扣款**的支付流水，两张表中都查不到，属于"绕过 pay_order 的直连渠道支付"：

| 场景 | 代码路径 | 流水载体 |
| --- | --- | --- |
| 无忧换货支付（换货运费/差价） | `TradeOrderReturnGoodsServiceImpl:751` → `PayOrderApi.orderReturnGoodsPay` → `client.unifiedOrder`（`PayOrderServiceImpl:846`） | `outTradeNo` = 换货单号，记录在 trade 模块换货单表；回调走 `/admin-api/pay/notify/orderReturnGoods/100` |
| 积分换货支付 | `TradeOrderPointExchangeServiceImpl:222` → `PayOrderApi.orderPointExchangePay` → `client.unifiedOrder`（`PayOrderServiceImpl:880`） | 同上，回调 `/admin-api/pay/notify/orderPointExchange/100` |

特点：不插 `pay_order`、不插 `pay_order_extension`（支付流水号由业务侧换货单号充当）、不创建 `trade_order`。**与微信/支付宝后台对账时，这部分交易在 pay_order 中缺失属正常现象。**

### 4.4 不产生 pay_order 的资金入账（对比参考）

- 书法大赛获奖奖金入钱包：`PayWalletUserWinPrizeDOServiceImpl` 直接操作钱包余额（无充值单、无支付单）。
- 管理端直接加减钱包余额同理。

---

## 五、总结速查表

| 业务动作 | trade_order | pay_order | 两表成对 |
| --- | --- | --- | --- |
| 商城普通下单（`/trade/order/create`） | ✅ 新建 | ✅ 新建（同事务，1:1） | ✅ |
| 商城积分活动下单（`/pointActivityCreate`，含 0 元单） | ✅ 新建 | ✅ 新建（0 元单直接 status=10） | ✅ |
| 商城下单后支付/回调/改价/取消/退款 | 更新已有 | 更新已有 | ✅（不新增行） |
| 用户删除已取消订单 | 逻辑删除（deleted=1） | 不动 | pay_order 残留（查不到 trade_order） |
| 钱包余额充值（`/pay/wallet-recharge/create`） | ❌ | ✅ 新建（app_id=8） | ❌ 只有 pay_order |
| 支付示例订单（`/pay/demo-order/create`） | ❌ | ✅ 新建（app_id=7） | ❌ 只有 pay_order |
| 换货/积分换货支付 | ❌ | ❌（直连渠道） | ❌ 两表皆无（对账盲区） |
| 获奖奖金/管理端调整钱包余额 | ❌ | ❌ | ❌ 两表皆无 |

**一句话回答需求**：

1. "基于 pay_order 生成 trade_order"的情况——**不存在**；方向是 trade_order 在下单事务内派生 pay_order，支付单永远晚于交易单产生，支付成功只更新不新建。
2. 只有 pay_order、没有 trade_order 的情况——**支付单并非商城下单产生**时，即：钱包余额充值（app_id=8，最大来源）与支付示例订单（app_id=7，联调用）；此外换货/积分换货支付是直连渠道的特殊形态，连 pay_order 都不产生。

---

## 六、附：关键源码索引

| 主题 | 位置 |
| --- | --- |
| pay_order 仅有的 3 个插入点 | `yudao-module-pay/yudao-module-pay-biz/src/main/java/cn/iocoder/yudao/module/pay/service/order/PayOrderServiceImpl.java:203,237,273` |
| trade_order 仅有的 2 个插入点 | `yudao-module-mall/yudao-module-trade-biz/src/main/java/cn/iocoder/yudao/module/trade/service/order/TradeOrderUpdateServiceImpl.java:312,367` |
| 商城下单创建支付单 | `TradeOrderUpdateServiceImpl.createPayOrder`（`:476`）、`TradeOrderConvert.convert`（`convert/order/TradeOrderConvert.java:105`） |
| 钱包充值创建支付单 | `PayWalletRechargeServiceImpl.createWalletRecharge`（`service/wallet/PayWalletRechargeServiceImpl.java:97`，`WALLET_PAY_APP_ID=8`） |
| demo 订单创建支付单 | `PayDemoOrderServiceImpl.createDemoOrder`（`service/demo/PayDemoOrderServiceImpl.java:91`，`PAY_APP_ID=7`） |
| 换货/积分换货直连支付 | `PayOrderServiceImpl.orderReturnGoodsPay`（`:846`）/ `orderPointExchangePay`（`:880`） |
| 商城应用编号与支付时效配置 | `yudao-server/src/main/resources/application.yaml`（`yudao.trade.order.app-id: 100`、`pay-expire-time: 2h`） |
| 订单逻辑删除（pay_order 残留场景） | `TradeOrderUpdateServiceImpl.deleteOrder`（`:936`） |
