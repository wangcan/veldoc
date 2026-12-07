# baseTool 基础工具模块 — 实施记录

- 需求来源：`.requirements/develop/base-tool/task.txt`（需求1；需求2 Swagger 文档本次明确忽略）
- 实施日期：2026-12-04
- 实施分支：`base`
- 短信相关实施记录：另见 `.requirements/md/develop/basetool/sms.md`

## 需求内容回顾

1. 用 nwidart/laravel-modules 新增通用的基础工具模块 baseTool；
2. 提供图像验证码相关功能；
3. 提供生成、读取二维码相关的功能；
4. 短信相关功能（见 sms.md）；
5. 涉及数据库时默认使用基于 MySQL 的基础数据库 `DB_DATABASE=online_passport`。

## 模块创建

```sh
php artisan module:make BaseTool --api --no-interaction
```

生成后按项目规范归一化：

- `routes/api.php` 重写为 `Route::prefix('v1/base-tool')` 分组（RouteServiceProvider 已挂
  `api` 前缀与 `api.` 路由名前缀，最终 URL `/api/v1/base-tool/*`）；
- 删除生成的 `routes/web.php`，并从 `RouteServiceProvider` 移除 `mapWebRoutes()`
  （API-only 模块，app boot 时不再加载不存在的 web 路由文件）；
- `BaseToolServiceProvider` / `EventServiceProvider` / `module.json` / 模块 `composer.json`
  保持生成态；模块状态由 `modules_statuses.json`（已提交）维护，`module:list` 显示 Enabled。

## 引入的依赖（均已获批准）

| 包 | 版本 | 用途 |
| --- | --- | --- |
| `endroid/qr-code` | ^6.1 | 二维码生成（PNG/SVG，纯 PHP） |
| `khanamiryan/qrcode-detector-decoder` | ^2.0 | 二维码识别（ZXing PHP 移植版，GD/Imagick） |
| `overtrue/easy-sms` | ^3.5 | 短信网关层（阿里云/腾讯云等 20+ 网关，见 sms.md） |

图形验证码不引入依赖：直接基于 GD 扩展（本机 `gd` + FreeType 可用，DejaVu TTF 字体命中
`/usr/share/fonts/truetype/dejavu/`，字体缺失时自动退化为 GD 内置字体）。

## 数据库接线（需求第 3、5 条）

按需求「涉及数据库时默认使用基于 MySQL 的基础数据库 `DB_DATABASE=online_passport`」：

- `config/database.php` 新增 `mod_base_tool` 连接：各项缺省回退到基础连接的 `DB_*`
  变量（`MOD_BASE_TOOL_DB_DATABASE` 缺省 → `env('DB_DATABASE', 'online_passport')`）。
  即：不单独配置时，baseTool 表与核心表同库（基础数据库 online_passport）；单独配置
  `MOD_BASE_TOOL_DB_*` 可让模块独立成库。`.env.example` 已补对应键。
- 模型与迁移按项目多库规范显式声明 `$connection = 'mod_base_tool'`（本仓库
  `check-db-binding` 钩子强制）；
- 本地 `.env` 已由需求方配置 `DB_CONNECTION=mysql`、`DB_DATABASE=online_passport`，
  验证：`php artisan config:show database.connections.mod_base_tool` → mysql/online_passport；
- 测试环境（`phpunit.xml`）：`MOD_BASE_TOOL_DB_DRIVER=sqlite` +
  `MOD_BASE_TOOL_DB_DATABASE=:memory:`，与核心连接同用内存 sqlite。
  `tests/TestCase.php` 的 `$connectionsToTransact = ['sqlite', 'mod_base_tool']`
  确保模块内存库的 PDO 在 `RefreshDatabase` 各用例间复用；
- 迁移命令：`php artisan module:migrate BaseTool --database=mod_base_tool --no-interaction`
  （本次开发机已执行 `php artisan migrate`，核心表与模块表均已落在 online_passport）。

## 图形验证码（GD 实现，零依赖）

实现：`Modules/BaseTool/app/Services/CaptchaService.php`

- 生成：从配置字符集（去掉易混淆的 I/O/0/1）随机取 `length` 位；GD 渲染 PNG
  （TTF 字体随机角度/抖动 + 干扰线 + 干扰点），返回 `data:image/png;base64,...`；
- 存储：仅存验证码的 sha256 摘要进缓存（键 `basetool:captcha:{uuid}`，TTL 300s），
  明文不落库不回传；
- 校验：`hash_equals` 常量时间比较，忽略大小写与首尾空白；命中即删除缓存键（一次性）；
- 配置（`Modules/BaseTool/config/config.php`，读取键 `config('basetool.captcha')`）：
  charset/length/ttl/width/height/font_size/noise_lines/noise_dots/fonts/cache_prefix。

## 二维码

实现：`Modules/BaseTool/app/Services/QrCodeService.php`

- 生成：`endroid/qr-code` Builder（`PngWriter`/`SvgWriter`），统一返回 data-uri
  （`data:image/png;base64,...` / `data:image/svg+xml;base64,...`）；
- 识别：`Zxing\QrReader`（SOURCE_TYPE_BLOB）读取上传图片二进制，返回解码文本；
  识别失败抛 `QrCodeDecodeException`；
- **字段命名**：资源字段名为 `data_uri` 而非 `data` —— JsonResource 默认把单体响应
  包裹在 `data` 键下，但负载已含 `data` 键时 Laravel 会跳过包裹，导致响应外形不一致
  （包裹/不包裹随字段名漂移）。

## API 端点（14 条，`php artisan route:list --path=api/v1/base-tool`）

| 方法 | 路径 | 说明 | 成功响应 |
| --- | --- | --- | --- |
| GET | `/api/v1/base-tool/ping` | 模块健康检查 | 200 |
| POST | `/api/v1/base-tool/captchas` | 生成验证码（可选 width/height/length） | 200 |
| POST | `/api/v1/base-tool/captchas/verify` | 校验验证码（一次性） | 200 `{valid}` |
| POST | `/api/v1/base-tool/qr-codes` | 生成二维码（content/size/format=png\|svg） | 200 |
| POST | `/api/v1/base-tool/qr-codes/decode` | 识别二维码（multipart 上传 image） | 200 `{content}` |
| POST | `/api/v1/base-tool/sms/verification-codes` | 发送短信验证码 | **201**（新建发送记录，信封调整 HTTP 200） |
| POST | `/api/v1/base-tool/sms/verification-codes/verify` | 校验短信验证码 | 200 `{valid}` |
| GET/POST/PUT/DELETE | `/api/v1/base-tool/sms/platforms`（`{platform}`） | 短信平台管理 CRUD（apiResource） | 见 sms.md |
| GET | `/api/v1/base-tool/sms/send-records`（`{record}`） | 发送记录只读 | 见 sms.md |

**单体 Resource 响应**保持 Laravel 默认包裹：`{"data": {...}, "http_code", "status}`；
集合分页响应 `{"data": [...], "links": {...}, "meta": {...}, "http_code", "status}`。

### 业务状态码与信封的交互（全链路实测）

| 场景 | 业务异常 / 响应 | 原始码 | 最终 HTTP | 响应体 |
| --- | --- | --- | --- | --- |
| 生成验证码/二维码 | 正常 | 200 | 200 | `{data, http_code: 200, status: 0}` |
| 发送验证码成功 | Resource(wasRecentlyCreated) | 201 | 200 | `{data, http_code: 201, status: 0}` |
| 二维码识别不出 | `QrCodeDecodeException` | 400 | 200 | `{message, http_code: 400, status: 1}` |
| 表单校验失败 | ValidationException | 422 | 200 | `{message, errors, http_code: 422, status: 1}` |
| 记录/平台不存在 | ModelNotFoundException | 404 | 404 | `{message, http_code: 404, status: 1}` |
| 短信发送冷却 | `SmsSendCooldownException` | 429 | 200 | `{message, http_code: 429, status: 1}` |
| 网关发送失败 | `SmsSendFailedException` | 502 | **500**（5xx 收敛） | `{message, http_code: 502, status: 1}` |
| 无可用短信平台 | `SmsPlatformUnavailableException` | 503 | **500**（5xx 收敛） | `{message, http_code: 503, status: 1}` |

领域异常 → HTTP 映射集中注册在 `bootstrap/app.php` 的 `withExceptions()`（项目约定）。

## 认证说明（开放端点白名单）

当前系统尚未安装任何认证守卫（`config/auth.php` 默认 guard `sanctum` 未定义，
laravel/sanctum 随用户中心模块落地）。且验证码类端点本身服务于**认证前**流程。
因此本模块全部端点为显式开放白名单（路由文件内有注释说明）；注意两点：

1. 认证落地后应给管理类端点（`sms/platforms`、`sms/send-records`）加 `auth:sanctum`；
2. **不要**在路由上直接加 `throttle:*` 中间件：`ThrottleRequests` 会解析
   `$request->user()` → 默认 guard sanctum → 直接抛「Auth guard [sanctum] is not
   defined」导致 500。发送频控目前由 SmsService 的业务冷却承担（见 sms.md），
   IP 级限流待认证守卫可用后补充。

## 测试

新增 38 个用例（全量套件 56 个用例、219 断言全绿）：

| 文件 | 覆盖 |
| --- | --- |
| `tests/Feature/BaseTool/CaptchaApiTest.php` | 生成（PNG 魔数校验）、自定义尺寸、422、校验命中/烧毁、错码/未知 id、422 |
| `tests/Feature/BaseTool/QrCodeApiTest.php` | PNG/SVG 生成、422、生成→识别回环、无码图 400、缺文件 422 |
| `tests/Feature/BaseTool/SmsPlatformApiTest.php` | 平台 CRUD、凭据脱敏、唯一性/驱动/凭据校验、默认平台切换、404、204 |
| `tests/Feature/BaseTool/SmsSendRecordApiTest.php` | 记录列表/筛选、验证码字段不回传、404、422 |
| `tests/Feature/BaseTool/SmsVerificationCodeApiTest.php` | 发送成功 201、网关失败 502、冷却 429、失败不冷却、503×2、422×2、校验烧毁 |
| `tests/Unit/BaseTool/SmsGatewayTest.php` | easy-sms 网关配置映射（aliyun/qcloud）、未知网关拒绝、映射表完整性 |

端点为开放白名单（无认证守卫），故无 401 用例（testing.md 的 401 覆盖要求仅适用于受保护端点）。

```sh
php artisan test --compact
# {"result":"passed","tests":56,"passed":56,"assertions":219}

vendor/bin/pint --dirty --format agent
# 通过（仅格式化了一个生成态 Provider 的注释/导入排序）
```

## 真机冒烟验证（MySQL online_passport + 真实出网）

`php artisan serve` 后 curl 实测：

- `GET /ping` → 200 信封正常；
- `POST /captchas` → 真实 PNG data-uri；错误码校验返回 `{"valid": false}`；
- `POST /qr-codes` (svg) → 真实 SVG data-uri；
- `GET /sms/platforms` → 返回 aliyun（默认）/tencent 两条种子数据，凭据已脱敏 `******`；
- `GET /sms/send-records` → 种子记录可见，无 `code` 字段；
- `POST /sms/verification-codes` → easy-sms 真实调用阿里云接口，测试凭据被平台拒绝
  （`Specified access key is not found`），按设计落库 failed 记录并返回
  `{http_code: 502, status: 1}` —— 换成真实凭据即可真实发送。

## 变更文件清单（模块外）

| 文件 | 变更 |
| --- | --- |
| `bootstrap/app.php` | 4 个领域异常的 render 映射 |
| `config/database.php` | 新增 `mod_base_tool` 连接（回退基础库） |
| `.env.example` | `MOD_BASE_TOOL_DB_*` 键 |
| `phpunit.xml` / `tests/TestCase.php` | 模块库内存 sqlite + 连接事务 |
| `composer.json` / `composer.lock` | 3 个已批准依赖 |
| `modules_statuses.json` | BaseTool 模块启用 |
| `.requirements/md/develop/basetool/sms.md` | 短信实施记录（本目录） |

## 已知边界与后续

1. 需求2（Swagger 3.0 接口文档）按需求文件明确本次忽略，待后续执行；
2. 认证守卫落地后补 `auth:sanctum`（管理端点）与 IP 级限流；
3. 验证码场景枚举 `SmsScene` 当前为 Register/Login/DeleteAccount/ResetPassword，
   新场景需扩展枚举并在平台 `config.templates` 补模板编码。
