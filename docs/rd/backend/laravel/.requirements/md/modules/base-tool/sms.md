# 短信功能实施记录（baseTool 模块）

- 需求来源：`.requirements/develop/base-tool/task.txt` 需求1 第 3 条
- 实施日期：2026-12-04
- 其他 baseTool 内容见：`.requirements/md/develop/basetool/base-tool.md`

## 需求内容回顾

1. 基于 MySQL 数据表管理维护短信平台；管理维护短信发送记录；
2. 发送验证码，支持不同验证码使用场景，如 注册/登录、注销等；
3. 短信相关数据表添加测试数据，包括 aliyun、tencent 平台。

## 总体设计

```
Controller（薄）
  └─ SmsService（验证码业务：冷却/生成/缓存/落库）
       ├─ SmsPlatformService（平台解析与 CRUD 事务）
       └─ SmsGateway（唯一 easy-sms 接触点：库表配置 → 网关配置 → 发送）
             └─ overtrue/easy-sms（aliyun / qcloud 等网关，真实出网）
```

- 发送层选用 `overtrue/easy-sms ^3.5`（需求方确认）：网关签名实现久经考验、
  内置 20+ 网关可零成本扩展（华为/天翼/创蓝/七牛……）。`SmsGateway` 是唯一接触
  easy-sms 的类：把 `SmsPlatform` 库表配置转换为 easy-sms 网关配置（**平台 code
  `tencent` 映射 easy-sms 网关名 `qcloud`**，映射表 `SmsGateway::GATEWAY_MAP`），
  并把结果/异常归一为 `{success, message_id, error}` 数组；
- 测试中以容器绑定 mock `SmsGateway`（`$this->mock(SmsGateway::class, ...)`），
  其配置映射逻辑另有纯单元测试（`tests/Unit/BaseTool/SmsGatewayTest.php`）。

## 数据表（迁移：`Modules/BaseTool/database/migrations/`）

### `sms_platforms`（短信平台）

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| id | bigint AI | 主键 |
| name | varchar(64) | 平台显示名称（如：阿里云短信） |
| code | varchar(32) unique | 平台标识=驱动名：`aliyun` / `tencent` |
| config | json | 驱动配置：凭据、签名、区域、各场景模板编码 |
| status | varchar(16) | `enabled` / `disabled`，默认 enabled |
| is_default | tinyint(1) | 是否默认发送平台（业务层保证全局唯一） |
| remark | varchar(255) nullable | 备注 |
| created_at / updated_at | timestamp | |

`config` 结构（aliyun / tencent 示例，即种子数据）：

```json
{
  "access_key_id": "LTAI5tMockAccessKeyId",       // tencent: sdk_app_id / secret_id
  "access_key_secret": "mockAccessKeySecret",     // tencent: secret_key
  "sign_name": "基础工具测试签名",
  "region": "cn-hangzhou",                        // tencent: ap-guangzhou
  "templates": {
    "register": "SMS_4651001",                    // tencent: 2401001
    "login": "SMS_4651002",
    "delete_account": "SMS_4651003",
    "reset_password": "SMS_4651004"
  }
}
```

### `sms_send_records`（发送记录）

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| id | bigint AI | 主键 |
| platform_id | bigint index | 发送所用平台 id（同库仅索引，无物理外键，完整性由服务层维护） |
| mobile | varchar(20) index | 接收手机号 |
| scene | varchar(32) index | 验证码场景（枚举值） |
| template | varchar(64) nullable | 平台侧模板编码 |
| params | json nullable | 模板变量（含验证码，API 不回传） |
| content | varchar(255) nullable | 发送内容描述 |
| code | varchar(8) nullable | 验证码明文（**仅内部留存排查，API 资源永不返回**） |
| status | varchar(16) | `sent` / `failed` |
| error_message | varchar(255) nullable | 失败原因（平台错误码+消息） |
| sent_at | timestamp nullable | 发送成功时间 |
| created_at / updated_at | timestamp | - |

复合索引 `(mobile, scene, created_at)` 支撑冷却/排查查询。

## 验证码场景（`Modules/BaseTool/app/Enums/SmsScene`）

| 枚举 | 值 | 说明 |
| --- | --- | --- |
| `Register` | register | 注册 |
| `Login` | login | 登录 |
| `DeleteAccount` | delete_account | 注销 |
| `ResetPassword` | reset_password | 找回密码（需求「等」的合理外延） |

场景用于：请求校验（`Enum` 规则）、平台模板解析（`config.templates[scene]`）、
记录与缓存键。新增场景 = 扩枚举 + 平台配置补模板编码。

## 发送流程（`SmsService::sendVerificationCode`）

1. **冷却检查**：缓存键 `basetool:sms:cooldown:{scene}:{mobile}` 存剩余秒数，
   命中抛 `SmsSendCooldownException`（→429）；冷却 60s（可配）；
2. **平台解析**（`SmsPlatformService::resolveDefault`）：优先「启用且默认」，
   其次任意启用平台，按 `is_default desc, id asc`；没有 → `SmsPlatformUnavailableException`（→503）；
3. **模板解析**：平台 `config.templates[scene]` 缺失 → 503（提示补配置）；
4. **验证码生成**：`code_length`（默认 6）位随机数字字符串；
5. **网关发送**：`SmsGateway::send`（easy-sms），10s 超时；
6. **落库**：无论成败都写入 `sms_send_records`（失败含 `error_message`）；
   失败抛 `SmsSendFailedException`（→502）；
7. **成功后置**：缓存验证码 sha256 摘要（`code_ttl` 默认 300s，键
   `basetool:sms:code:{scene}:{mobile}`），并写入冷却键。

**失败不进入冷却**：用户可立即重试；冷却仅在成功后设置（有测试覆盖）。

校验（`verifyCode`）：`hash_equals` 常量时间比较摘要，命中即删除缓存键（一次性）。
跨模块（如未来的用户中心）应直接注入 `SmsService` 调用这两个方法。

## 异常 → HTTP 映射（`bootstrap/app.php`）

| 异常 | 映射码 | 最终 HTTP（经信封） | 响应体 |
| --- | --- | --- | --- |
| `SmsSendCooldownException` | 429 | 200 | `{message: "发送过于频繁，请 N 秒后再试", http_code: 429, status: 1}` |
| `SmsSendFailedException` | 502 | 500（5xx 收敛） | `{message: 平台错误详情, http_code: 502, status: 1}` |
| `SmsPlatformUnavailableException` | 503 | 500（5xx 收敛） | `{message: "短信服务不可用：...", http_code: 503, status: 1}` |

## API 端点

| 方法 | 路径 | 说明 |
| --- | --- | --- |
| POST | `/api/v1/base-tool/sms/verification-codes` | `{mobile, scene}` 发送验证码；成功 `http_code: 201`（新建记录），负载为发送记录资源 + `message: 验证码已发送` |
| POST | `/api/v1/base-tool/sms/verification-codes/verify` | `{mobile, scene, code}` → `{valid, message}` |
| GET/POST | `/api/v1/base-tool/sms/platforms` | 平台分页列表（`code`/`status`/`per_page` 筛选）/ 新建（201） |
| GET/PUT/DELETE | `/api/v1/base-tool/sms/platforms/{platform}` | 详情 / 更新（整体替换，config 需完整提交）/ 删除（204） |
| GET | `/api/v1/base-tool/sms/send-records` | 记录分页列表（`mobile`/`scene`/`platform_id`/`status`/`per_page`） |
| GET | `/api/v1/base-tool/sms/send-records/{record}` | 记录详情 |

表单校验要点：手机号中国大陆格式 `^1[3-9]\d{9}$`；scene 走 `Enum` 规则；
平台 code 限定 `aliyun|tencent`（`SmsPlatform::SUPPORTED_CODES`）+ 库内唯一
（`unique:mod_base_tool.sms_platforms`）；按驱动补充凭据必填
（`ValidatesSmsPlatformConfig` trait：aliyun 需 access_key_id/secret，
tencent 需 sdk_app_id/secret_id/secret_key）。

## 安全约定

- **凭据脱敏**：`SmsPlatformResource` 将 `access_key_id/access_key_secret/secret_id/secret_key`
  值替换为 `******`，明文凭据永不回传（有测试断言）；
- **验证码不回传**：发送/记录资源的 `code`、`params` 字段不出现在任何 API 响应；
  验证码仅在发送记录中内部留存（排查/演示用途）；
- 缓存中只存验证码的 sha256 摘要；
- 更新平台为 PUT 整体替换语义：客户端需提交完整 config（GET 返回的是脱敏视图）。

## 测试数据（种子）

`php artisan module:seed BaseTool`（`SmsPlatformSeeder` + `SmsSendRecordSeeder`，
幂等 firstOrCreate）：

- 平台：`aliyun`（阿里云短信，默认、启用）+ `tencent`（腾讯云短信，启用），
  均为**测试凭据**（见上文 config 结构，不可真实发送）；
- 记录：8 条 —— aliyun 5 条（注册×2、登录成功/失败、注销）、tencent 3 条
  （注册、找回密码、登录失败）；
- 已在开发机基础库 `online_passport` 执行：`SELECT COUNT(*) FROM sms_send_records` → 8。

工厂（`Modules/BaseTool/database/factories/`）带 `aliyun()/tencent()/default()/disabled()`
与 `failed()` 状态，供测试使用。

## 真实发送的启用方式

把 `sms_platforms.config` 中对应平台的凭据换成真实值（阿里云
AccessKeyId/Secret + 签名 + 模板编码；腾讯云 SmsSdkAppId/SecretId/SecretKey + 模板 ID）
即可，无需改代码。本次冒烟实测：easy-sms 以测试凭据真实调用了
`dysmsapi.aliyuncs.com`，平台返回「Specified access key is not found」，
按设计落库 failed 记录并回 `{http_code: 502, status: 1}`。

## 测试

`tests/Feature/BaseTool/SmsVerificationCodeApiTest.php`（10 例）+
`SmsPlatformApiTest.php`（9 例）+ `SmsSendRecordApiTest.php`（4 例）+
`tests/Unit/BaseTool/SmsGatewayTest.php`（4 例），覆盖：发送成功（网关收到默认平台
与正确模板、记录 sent）、网关失败（502 + failed 记录）、冷却（429）、失败不冷却、
无平台/缺场景模板（503×2）、手机号与场景 422、验证码校验命中/一次性/错码、
平台 CRUD 全链路（脱敏/唯一/凭据校验/默认切换/404/204）、记录只读与字段不回传。

```sh
php artisan test tests/Feature/BaseTool/ tests/Unit/BaseTool/ --compact
# {"result":"passed","tests":38,"passed":38,"assertions":180 ...}
```
