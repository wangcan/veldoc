# 微信物流推送功能分析

> 需求来源：`.requirements/info/task.txt`（2026-11-24）
> 分析范围：微信物流推送的实现方式、推送流程、推送失败原因
> 关联代码分支：`dev-prize`

## 1. 功能概述

本项目对接的是**微信小程序「发货信息管理」**能力（微信小程序订单中心）。订单发货后，服务端把发货信息（快递公司 + 物流单号，或虚拟发货）通过微信官方接口上报给微信平台，微信在「小程序订单中心 / 订阅消息」里向用户展示物流状态。

核心对接的微信接口有两个：

| 用途 | 接口 | 代码位置 |
| --- | --- | --- |
| 获取 access_token（稳定版） | `POST https://api.weixin.qq.com/cgi-bin/stable_token` | `SocialClientServiceImpl.java:72` |
| 上报发货信息 | `POST https://api.weixin.qq.com/wxa/sec/order/upload_shipping_info?access_token=xxx` | `SocialClientServiceImpl.java:74-75` |

这是微信对「微信支付订单」的合规要求：支付后的订单需要在规定时效内上报发货信息，否则会影响小程序的相关功能（如搜索、支付能力）。

## 2. 涉及模块与代码位置

跨两个业务模块（符合芋道「跨模块走 `-api`」的约定）：

| 层 | 模块 | 类/文件 | 职责 |
| --- | --- | --- | --- |
| API 接口 | `yudao-module-system-api` | `api/social/SocialClientApi.java:46-50` | `uploadShippingInfo(String jsonStr)`，注释「推送微信物流」 |
| API 实现 | `yudao-module-system-biz` | `api/social/SocialClientApiImpl.java:48-49` | 直接透传给 `SocialClientService` |
| 微信调用 | `yudao-module-system-biz` | `service/social/SocialClientServiceImpl.java:317-330` | 组 URL + HTTP 调用微信，判断 `errmsg=="ok"` |
| token 获取 | 同上 | `SocialClientServiceImpl.java:282-294` | 每次推送实时请求 `stable_token`（无缓存） |
| 业务编排 | `yudao-module-trade-biz` | `service/order/JushuitanOrderServiceImpl.java` | 4 个推送方法、2 个聚水潭查询方法 |
| 定时任务 | `yudao-module-trade-biz` | `job/order/*.java` | 3 个相关 Job（见下文） |
| 数据落库 | `yudao-module-trade-biz` | `TradeOrderDO.java:376-380` 等 | `wechat_push_status` / `wechat_push_result_body` |

携带推送状态的表（3 张，字段同名）：

- `trade_order`（`TradeOrderDO.java:376-380`：`wechat_push_status` 注释「1-成功」、`wechat_push_result_body`）
- `trade_order_point_exchange`（积分兑换订单，`TradeOrderPointExchangeDO.java:85-86`）
- `trade_order_return_goods`（无忧换货订单，`TradeOrderReturnGoodsDO.java:157-160`）

配置开关（`yudao-server/src/main/resources/application-{dev,test,pro}.yaml:313-316`）：

```yaml
projectDisposition:
  pushOrder: true   # 是否推送订单到聚水潭（也控制积分兑换微信推送 Job）
  queryOrder: true  # 是否从聚水潭查询订单详情（链路 1/2 的总开关）
```

## 3. 推送流程

系统有**三条独立的推送链路**，全部最终收敛到 `socialClientApi.uploadShippingInfo(jsonStr)`。

### 3.1 链路一：普通实物订单（主链路，依赖聚水潭 ERP）

```
用户微信支付成功
   │  pay_order 生成、trade_order 置为已付款(status=10)
   ▼
[JushuitanOrderPushJob 定时任务]
   │  pushOrderToJushuitan() (JushuitanOrderServiceImpl.java:330)
   │  批量把已付款订单推送到聚水潭 ERP
   │  成功 → push_status=1, 记录 jushuitan_so_id, push_time
   ▼
[JushuitanOrderDetailQueryJob 定时任务]
   │  orderQueryFromJushuitan() (JushuitanOrderServiceImpl.java:544)
   │  筛选条件 (TradeOrderMapper.java:200-217)：
   │    status=10 已付款、push_status=1 已推聚水潭、pay_time 近 10 天、
   │    push_time 早于 5/18 小时前(错峰)、order_query_status != 2 未查到物流、
   │    失败重试<5、查询次数<50、未退款(refund_status!=10)、limit 30
   │  调聚水潭 queryOrderDetail 查订单状态
   ▼
聚水潭订单状态 = Sent（已发货）
   │  拿到 logistics_company（快递公司）、l_id（物流单号）
   │  订单置 DELIVERED、记 logistics_id/logistics_no、发短信
   ▼
判断发货方式 (JushuitanOrderServiceImpl.java:633-638)
   ├─ "无需物流" 或 物流单号为空 → logisticsPushVirtual(id)   虚拟发货
   └─ 有物流单号               → logisticsPush(id, 公司, 编码, 单号) 实物发货
   ▼
组装报文 → socialClientApi.uploadShippingInfo(jsonStr)
   ▼
微信返回 errmsg == "ok"？
   ├─ 是 → wechat_push_status=1，wechat_push_result_body 记录原始响应
   └─ 否/异常 → 降级调 logisticsPushVirtual(id)（改用虚拟发货方式重推一次）
```

### 3.2 链路二：无忧换货（退货补发）订单

`JushuitanOrderReturnGoodsDetailQueryJob` → `orderQueryReturnGoodsFromJushuitan()`（`JushuitanOrderServiceImpl.java:688`），逻辑与链路一类似，查询对象换成 `trade_order_return_goods`（筛选条件 `TradeOrderReturnGoodsMapper.java:35-50`）。聚水潭已发货后调用 `logisticsPushVirtualForReturnGoods(id)`（`JushuitanOrderServiceImpl.java:1046`）：

- **无 `pay_callback_text`（微信支付回调原文）→ 直接不推**，`wechat_push_status=0`，`wechat_push_result_body="无微信支付回调信息"`；
- 有回调 → 从中解析 `channelOrderNo` 作为微信支付单号上报，`logistics_type=3` 虚拟发货。

### 3.3 链路三：积分兑换（虚拟商品）订单

`OrderPointExchangeWechatPushJob`（`OrderPointExchangeWechatPushJob.java`，受 `pushOrder` 开关控制，`@TenantJob` 多租户）→ `orderPointExchangeWechatPush()`（`JushuitanOrderServiceImpl.java:1200-1255`）：

筛选 SQL（`TradeOrderPointExchangeMapper.xml:28-34`）：

```sql
SELECT ... FROM trade_order_point_exchange
WHERE status = 10                -- 已支付
  AND pay_price > 0              -- 有实付金额（纯 0 元积分单不推）
  AND wechat_push_status != 1    -- 未成功过
  AND create_time > date_add(now(), INTERVAL -3 day)   -- 近 3 天
```

每单 `Thread.sleep(2000)` 防微信限流，从 `pay_callback_text` 解析 `channelOrderNo` 作为 `transaction_id`，`logistics_type=3` 推送。**失败会随下轮 Job 自动重试**（3 天窗口内）。

### 3.4 测试/手工入口

`AdminTestController.java:46-47`：`logisticsPush(id)`，以「中通 / STO」手工推送指定订单，用于排查。

## 4. 上报报文结构（upload_shipping_info 请求体）

以实物发货 `logisticsPush()`（`JushuitanOrderServiceImpl.java:1114-1197`）为例：

```json
{
  "logistics_type": 1,            // 1 实体快递；3 虚拟商品（话费充值/点卡等无实体配送）
  "delivery_mode": 1,             // 1 UNIFIED_DELIVERY 统一发货
  "order_key": {
    "order_number_type": 2,       // 2 = 使用微信支付单号定位订单
    "transaction_id": "42000...", // pay_order.channel_order_no（微信支付 transaction_id）
    "out_trade_no": "o20260..."   // pay_order.no（商户侧单号）
  },
  "shipping_list": [{
    "item_desc": "毛笔|墨汁",      // SKU 名称拼接，超 115 字符截断；兜底「六品堂商城订单」
    "tracking_no": "SF123...",    // 物流单号
    "express_company": "SF",      // 快递公司编码
    "contact": { "receiver_contact": "138****5678" }  // 仅顺丰(SF)必填，收件人手机号脱敏
  }],
  "upload_time": "2026-11-24T10:00:00+08:00",  // ISO8601，代码截掉 [ZoneId] 后缀
  "payer": { "openid": "ozpEG..." }             // memberUserApi.getUser(userId).getOpenid()
}
```

关键取数路径：

- `transaction_id` / `out_trade_no`：`tradeOrderMapper.getPayOrderForWeChat(payOrderId)`（`TradeOrderMapper.xml:5-8`，直查 `pay_order` 表的 `id, no, channel_order_no`）；
- 链路二/三不走 `pay_order`，直接解析订单上冗余的 `pay_callback_text`（支付回调原文 JSON）取 `channelOrderNo`；
- `openid`：`memberUserApi.getUser()` 跨模块查会员（用户可能查不到或 openid 为空）。

`SocialClientServiceImpl.uploadShippingInfo()`（317-330 行）本身非常薄：拼 token → `HttpUtil.post` → `errmsg=="ok"` 判定 → 返回 `{status: Boolean, resultBody: 微信原始响应}`。**没有 errcode 映射、没有重试、没有 token 缓存**。

## 5. 推送失败原因汇总

### 5.1 业务侧前置拦截（主动不推）

| 原因 | 判定代码 | 落库表现 |
| --- | --- | --- |
| 对公转账订单（支付宝/银行对公渠道，无微信支付单号） | `isPublicPay()`（`JushuitanOrderServiceImpl.java:1293`，渠道码 `zhifubao_corporate_transfer` / `bank_corporate_transfer`） | `resultBody="对公转账订单"`，不推 |
| 无忧换货单无微信支付回调（`pay_callback_text` 为空） | `logisticsPushVirtualForReturnGoods:1051` | `status=0`，`resultBody="无微信支付回调信息"` |
| `pay_order` 查不到（链路一） | `getPayOrderForWeChat` 返回 null，整个 if 跳过 | **状态不落库、无任何痕迹** |
| 订单已退款 | 筛选条件 `refund_status != 10` | 不进查询列表，永不推送 |
| 拼团未成功 | `combinationRecordApi.checkCombinationRecordSuccess` 过滤 | 不进链路 |
| 聚水潭订单已取消（Cancelled） | `JushuitanOrderServiceImpl.java:639` | 记 `order_query_fail_result`，不再查询 |
| 聚水潭查无此单（推送失败/单号错） | `JushuitanOrderServiceImpl.java:659-668` | 失败重试 5 次后放弃 |
| Job 开关关闭 | `projectDisposition.pushOrder/queryOrder=false` | 链路整体不执行 |
| 积分兑换单 `pay_price=0` | 筛选 SQL | 不推送 |
| 聚水潭状态非 Sent/Merged/Cancelled（如发货中超时） | `:646-656` | 查询次数+1，50 次后记失败原因 |

### 5.2 微信接口返回失败（`errmsg != "ok"`）

具体 errcode 留痕在 `wechat_push_result_body`，代码不做映射。结合微信「发货信息管理」文档，常见失败码：

| 场景 | 典型原因 |
| --- | --- |
| `40001` token 无效 | 每次推送实时调 `stable_token`（`SocialClientServiceImpl.java:282`），appid/secret 配错、IP 不在白名单时 token 为 null/失效，必然失败 |
| 订单参数不匹配 | `transaction_id`/`out_trade_no` 与真实微信支付单不一致（如订单实际不是微信支付、支付单号冗余错误） |
| `payer.openid` 缺失或不匹配 | 用户查不到（`memberUserApi.getUser` 返回 null → payer 为空 map）、用户 openid 为空（非微信渠道注册用户）、openid 与支付单归属不符 |
| 顺丰必填收件人手机号 | 微信对顺丰（SF）强制要求 `receiver_contact`；订单 `receiver_mobile` 为空则不带该字段 → 参数错误 |
| 发货超时效 | 微信要求支付后规定时限内上报，超期上报被拒（合规处罚场景） |
| 发货信息重复/冲突 | 同一支付单已上报过不同发货信息（幂等冲突）；`logisticsPush` 失败后降级 `logisticsPushVirtual` 改推虚拟发货，两次报文类型不一致可能触发 |
| 权限/类目问题 | 小程序未开通发货信息管理权限、`miniprogram` 配置的 appid 与支付商户号不匹配 |
| 限流 | 微信侧接口限频（代码仅靠 `Thread.sleep(2000)` 缓解） |

### 5.3 程序/网络异常（catch 分支）

- `HttpUtil.post` 网络超时/不可达 → 抛异常，链路一降级 `logisticsPushVirtual`，其余仅打日志；
- `memberUserApi.getUser` 远程调用异常 → 同上；
- **顺丰手机号截断越界**：`logisticsPush:1159` 用 `substring(0,3)+substring(7)` 脱敏，若 `receiver_mobile` 长度不足 11 位（历史脏数据）抛 `StringIndexOutOfBoundsException` → 进 catch → 降级虚拟推送；
- **积分兑换单 `pay_callback_text` 为 null**：`JSONObject.parseObject(null)` 返回 null 后 `.getString("channelOrderNo")` NPE，`e.printStackTrace()` 吞掉（`JushuitanOrderServiceImpl.java:1251-1253`），该单每轮 Job 重试直至 3 天窗口过期；
- `upload_time` 格式：`ISO_ZONED_DATE_TIME` 手工截掉 `[Asia/Shanghai]` 后缀（`:1016-1017`），服务器时区非东八区时会偏移。

### 5.4 失败后的重试机制（三条链路差异大）

| 链路 | 失败后行为 |
| --- | --- |
| 普通订单（链路一） | `logisticsPush` 失败 → **仅降级重推一次**虚拟发货；再失败 `wechat_push_status` 保持 null，**没有后台重推 Job**（聚水潭已发货 `order_query_status=2` 后移出查询列表，不会再次触达） |
| 无忧换货（链路二） | 失败落 `status=0`，无重试 |
| 积分兑换（链路三） | `wechat_push_status != 1` + 近 3 天 → **每轮 Job 自动重试**（唯一有重推机制的链路） |

> 排查建议：普通订单推送失败优先查 `trade_order.wechat_push_result_body`（微信原始响应，含 errcode）；为 null 且 `order_query_status=2` 的，多半是「pay_order 查不到」或异常被 catch 的静默失败，需按订单 id 检索日志关键字「实物物流发货信息推送 / 虚拟物流发货信息推送」。

## 6. 实现方式小结（观察到的薄弱点）

1. `wechat_push_status` 语义不统一：普通订单只在成功时置 1（失败保持 null），换货单失败显式置 0，积分兑换靠 `!=1` 重试 —— 三张表口径不一致。
2. `getPayOrderForWeChat` 返回 null 时静默跳过，无失败落库、无告警。
3. token 无缓存：每单推送都先请求一次 `stable_token`（好在 stable_token 接口幂等，但翻倍了 HTTP 调用）。
4. 异常处理粗：`e.printStackTrace()`（积分兑换）、`System.out.println`（查询 Job）与项目 `@Slf4j` 规范不符。
5. 手写 HashMap 组 JSON 而非 DTO + 序列化，`upload_time` 靠字符串截断，类型不安全。
6. 普通订单链路完全依赖聚水潭回传物流号，自发货（不走聚水潭）订单不会被推送（`push_status` 不会置 1）。

## 7. 相关 Job 一览

| Job 类（bean name） | 作用 | 开关 |
| --- | --- | --- |
| `JushuitanOrderPushJob` | 已支付订单推聚水潭（链路一上游） | `pushOrder` |
| `JushuitanOrderDetailQueryJob` | 查聚水潭物流 → 推微信（链路一） | `queryOrder` |
| `JushuitanOrderReturnGoodsDetailQueryJob` | 查换货单物流 → 推微信（链路二） | — |
| `JushuitanOrderReturnGoodsPushJob` | 换货单推聚水潭 | — |
| `OrderPointExchangeWechatPushJob` | 积分兑换订单推微信（链路三） | `pushOrder` |

> Job 通过 infra 定时任务管理（`JobHandler` bean name 注册），执行频率在管理后台配置，代码中无 cron 硬编码。
