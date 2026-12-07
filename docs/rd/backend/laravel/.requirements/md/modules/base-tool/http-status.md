# API 统一状态码与业务层响应字段 — 实施记录

- 需求来源：`.requirements/develop/base/api-response.txt`
- 实施日期：2026-12-02
- 实施分支：`dev`
- 调整记录：2026-12-02 —— `status` 判定基准由「调整后 HTTP 状态码」改为「原始 HTTP 状态码」：
  400/422/429 等被调整为 HTTP 200 的错误码，`status` 由 `0` 改为 `1`（需求方确认）。
  涉及 `NormalizeApiResponse`、对应功能测试（新增 429 用例）、需求源文件与本记录。

## 需求内容回顾

项目所有 API 接口返回规则：

1. HTTP 状态码为 200、401、403、404、500 时保持不变；5xx 调整为 500；其余所有状态码调整为 200；
2. 所有接口响应体新增 `http_code` 字段（业务层代码），保存初始（调整前）的 HTTP 状态码；
3. 所有接口响应体新增 `status` 字段（业务层代码）：原始 HTTP 状态码为 2xx 成功类时取 `0`，其他情况取 `1`（含被调整为 200 的 400/422/429 等错误码）；
4. 认证失败以接口（JSON）方式返回 401。

## 实现方案

采用**全局中间件**实现，属于跨模块共享关注点，放在根 `app/` 层（符合 `.claude/rules/multi-module.md` 约定）：

- 新增 `App\Http\Middleware\NormalizeApiResponse`，在 `bootstrap/app.php` 中通过
  `$middleware->prepend(...)` 注册到**全局中间件栈的最外层**。
- 选择最外层的原因：Laravel 13 的路由管道（`Illuminate\Routing\Pipeline`）会把每一层抛出的
  异常就地转换为 HTTP 响应后再向外传递。注册在最外层可保证中间件同时看到：
  - 控制器/服务正常返回的响应；
  - 异常渲染出的响应（认证 401、验证 422、未找到 404、服务器错误 500、限流 429 等）；
  - 全局中间件自身抛出的异常（如维护模式 503、请求体过大 413）以及路由未匹配的 404。
- 作用范围：仅 `api/*` 路径（与 `bootstrap/app.php` 中已有的 `shouldRenderJsonWhen` 判断保持一致），
  Web 路由与健康检查 `/up` 不受影响。

### 认证失败返回 401（需求第 4 条）

`bootstrap/app.php` 中已有配置：

```php
$exceptions->shouldRenderJsonWhen(
    fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
);
```

该配置使 `AuthenticationException` 在 API 请求下渲染为 401 JSON（`{"message": "Unauthenticated."}`），
本需求未改动该逻辑，由 `test_unauthenticated_request_returns_401_json_with_envelope` 用例验证：
未认证请求返回 HTTP 401 + JSON 响应体（含信封字段）。

## 状态码映射表

| 原始状态码（http_code 保存值） | 调整后 HTTP 状态码 | status | 说明 |
| --- | --- | --- | --- |
| 200 | 200 | 0 | 保持不变 |
| 201 / 202 / 204 等成功类 | **200** | 0 | 其余状态码统一调整为 200 |
| 3xx（API 不应出现重定向） | **200** | 1 | 违反 API 规则的异常响应，按错误处理 |
| 400 / 422 / 429 等非保留 4xx | **200** | 1 | 原始码为错误码，原始码通过 `http_code` 传递 |
| 401 | 401 | 1 | 保持不变（认证失败，JSON 返回） |
| 403 | 403 | 1 | 保持不变 |
| 404 | 404 | 1 | 保持不变（含路由不存在的 404） |
| 500 | 500 | 1 | 保持不变 |
| 502 / 503 / 504 等其他 5xx | **500** | 1 | 5xx 统一收敛为 500 |

## 响应体结构

原有响应体字段保持不变，顶层合并两个业务层字段（非对象体例外见下）：

```json
{
    "message": "...",
    "errors": { "...": [] },
    "http_code": 422,
    "status": 1
}
```

- `http_code`：int，初始 HTTP 状态码（调整前的原始值）；
- `status`：int，原始状态码为 2xx 成功类时为 `0`，否则为 `1`（含被调整为 HTTP 200 的 400/422/429 等错误码）。

## 变更文件清单

| 文件 | 变更 |
| --- | --- |
| `app/Http/Middleware/NormalizeApiResponse.php` | 新增，状态码调整与信封字段合并逻辑 |
| `bootstrap/app.php` | 全局中间件注册（`$middleware->prepend(...)`） |
| `tests/Feature/ApiResponseNormalizationTest.php` | 新增，15 个功能测试用例 |
| `.requirements/md/develop/base/http-status.md` | 本记录文件 |

## 测试验证

运行命令：

```sh
php artisan test tests/Feature/ApiResponseNormalizationTest.php --compact
```

覆盖用例（16 个，37 项断言，全部通过）：

| 用例 | 覆盖点 |
| --- | --- |
| `test_api_success_returns_200_with_business_envelope` | 200 保持 + 信封字段 + 原字段保留 |
| `test_created_201_returns_200_and_preserves_http_code_201` | 201 → 200，`http_code` 保存 201 |
| `test_no_content_204_returns_200_with_envelope_only_body` | 204 空响应体 → 200 + 纯信封体 |
| `test_bad_request_400_returns_200_with_error_status` | 400 → 200，`status=1`（"其余状态码"分支） |
| `test_rate_limited_429_returns_200_with_error_status` | 429 → 200，`status=1`，`http_code` 保存 429 |
| `test_validation_422_returns_200_with_error_status` | 验证失败 422 → 200，`status=1`，`errors` 保留 |
| `test_unauthenticated_request_returns_401_json_with_envelope` | 需求第 4 条：401 JSON + 信封 |
| `test_forbidden_403_is_kept_with_error_status` | 403 保持 + `status=1` |
| `test_not_found_404_is_kept_with_error_status` | 404 保持 + `status=1` |
| `test_unknown_api_route_returns_404_with_envelope` | 路由不存在的 404（路由层渲染）同样带信封 |
| `test_server_error_500_is_kept_with_error_status` | 500 保持 + `status=1` |
| `test_unavailable_503_returns_500_and_preserves_http_code_503` | 5xx → 500，`http_code` 保存 503 |
| `test_non_json_api_body_is_replaced_by_the_envelope` | 非 JSON 响应体被信封替换，Content-Type 置为 JSON |
| `test_json_list_body_is_wrapped_under_data_key` | JSON 列表体包裹到 `data` 键，顶层保持对象 |
| `test_non_api_responses_are_not_normalized` | 非 API 路径响应不受影响 |
| `test_binary_file_download_response_is_left_untouched` | 文件下载响应不包装、不调整 |

实际执行结果（2026-12-02）：

```
$ php artisan test tests/Feature/ApiResponseNormalizationTest.php --compact
PASS Tests\Feature\ApiResponseNormalizationTest (16 tests, 37 assertions)

$ php artisan test --compact   # 全量
PASS (18 tests, 39 assertions)

$ vendor/bin/pint --dirty --format agent
PASS
```

## 设计说明与边界情况

1. **422/400/429 等 → 200 且 `status=1`**：经需求方确认（2026-12-02 调整），`status` 按**原始**
   （调整前）HTTP 状态码判定：2xx 成功类为 `0`，其余为 `1` —— 含被调整为 HTTP 200 的 400/422/429
   等错误码，以及 API 中不应出现的 3xx。客户端可用 `status` 统一判断业务成败，再用 `http_code`
   区分具体错误类型。
2. **非 JSON 响应体**：`api/*` 下返回非 JSON 体（含空体）时，响应体替换为仅含信封字段的 JSON 对象，
   Content-Type 置为 `application/json`；JSON 列表/标量体则包裹到 `data` 键下，保证顶层始终为对象。
   本项目规则要求 API 一律返回 JSON（`.claude/rules/laravel-api.md`），此类响应本身即属违规。
3. **不处理的对象**：文件下载（`BinaryFileResponse`）与流式响应（`StreamedResponse` 及其子类）无法附加
   JSON 信封，直接原样返回，状态码亦不调整。
4. **无法覆盖的极端场景**：框架启动阶段（bootstrap，如配置缺失、Provider 启动异常）的失败发生在中间件
   栈建立之前，其 500 响应不经本中间件（属基础设施级故障，非 API 业务响应）。
5. **数值精度**：响应体解码使用 `JSON_BIGINT_AS_STRING`，超出 PHP 整型范围的大整数（如雪花 ID）会转为
   字符串而非丢失精度。
6. 大整数外的常规字段解码后重新编码，原响应体的编码选项（`JsonResponse` 自身选项）保持不变。

## 对后续模块开发的影响

- 所有 `api/v1/*`、`api/v2/*` 模块接口自动获得统一信封，模块内无需（也不应）再实现响应格式逻辑；
- 模块接口的业务失败（领域异常）若需要特定 HTTP 状态，只需落在 401/403/404/500 语义内，或接受被归一
  为 200 并通过 `http_code` 传递原始码；
- 测试断言响应时请注意：验证类 422 用例的 HTTP 状态已变为 200（用 `http_code` 断言原始码，`status` 为 `1`）。
