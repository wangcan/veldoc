# 模块 API 接口文档生成命令（module:api-docs）— 实施记录

- 需求来源：`.requirements/develop/base-tool/task.txt` 需求2（需求源文件后续
  已由需求方整理移除，历史路径引用保留）
- 实施日期：2026-12-07
- 实施分支：`base`
- 调整记录：2026-12-07 —— 需求方要求输出根目录由 `.requirements/modules/`
  调整为 `.requirements/md/modules/`（与需求方整理的模块文档目录
  `.requirements/md/modules/{模块}/` 同树存放）；涉及
  `config('basetool.api_docs.base_dir')` 与已生成文档位置。
- 注意：task.txt 中「本次忽略」段（需求1：模块基础功能，已由前序迭代实现）
  未在本轮处理；其「执行结果保存到 base-tool.md」的指引同属忽略段，
  本需求（需求2）记录保存于本文件。

## 需求内容回顾

在 baseTool 模块下，生成一条为项目各个模块的 API 接口生成接口文档的命令：

1. 命令接收模块代码参数（如 baseTool、userCenter），按模块代码为其 API 接口
   生成文档；
2. 命令接收接口类型参数：全量 / 增量（未指定默认全量）：
   - 全量：为模块下所有接口生成文档，并记录当前全量的标识；
   - 增量：仅为上次全量记录之后新增的接口生成文档；
3. 文档格式：符合 Swagger 3.0（即 OpenAPI 3.0）的 JSON 文件；
4. 存储路径：全量 `.requirements/md/modules/{模块路径}/api.json`，
   增量 `.requirements/md/modules/{模块路径}/api-new.json`。

## 命令

```sh
php artisan module:api-docs {模块代码} [--type=full|incremental] [--path=输出根目录]
```

| 参数 | 说明 |
| --- | --- |
| `module`（必填） | 模块代码：baseTool、userCenter 等，大小写与分隔符不敏感（`USERCENTER`、`user-center` 均可） |
| `--type` | `full`（默认，别名 `全量`/`all`）或 `incremental`（别名 `增量`/`新增`/`new`）；非法值报错退出码 1 |
| `--path` | 输出根目录覆盖（缺省 `config('basetool.api_docs.base_dir')` = `.requirements/md/modules`；测试用） |

示例：

```sh
# 全量：所有接口 + 记录全量标识
php artisan module:api-docs userCenter
# → .requirements/md/modules/user-center/api.json

# 增量：仅上次全量之后新增的接口
php artisan module:api-docs userCenter --type=incremental
# → .requirements/md/modules/user-center/api-new.json
```

实现：命令 `Modules\BaseTool\Console\GenerateApiDocsCommand`（薄壳，注册于
`BaseToolServiceProvider::$commands`），生成逻辑在
`Modules\BaseTool\Services\ApiDocsService`。

## 全量 / 增量机制

- **全量标识**：全量文档顶层携带 `x-full-snapshot` 扩展字段（OpenAPI 允许
  `x-` 扩展）—— `{generated_at, routes[]}`，routes 为本次全量时刻模块全部
  路由操作的标识（`METHOD uri`，排序去重）。
- **增量**：读取 `api.json` 的 `x-full-snapshot.routes`，当前路由集合与之做差
  集，仅新增路由进入 `api-new.json`（并带 `x-incremental.since` 指向基准快照
  时间）；无新增时生成 paths 为空的合法文档并提示。缺全量基准（api.json 不存在
  或无快照字段）时报错退出，不猜测基准。
- 快照比对以「路由操作」为单位（方法 + URI），路由名变化不影响增量判定。

## 文档生成内容

- **路由发现**：扫描路由表，按模块 URL 前缀 `api/v1/{kebab}/*` 过滤
  （模块代码归一化匹配 nwidart 模块名）。
- **每个操作**（OpenAPI 方法键小写，`get/post/put/delete`）：
  - `tags`：控制器短名去 `Controller`（如 SmsPlatform、User）；
  - `summary` / `description`：控制器方法 PHPDoc 首行 / 其余行（本项目控制器
    均有中文注释，无注释时回退路由名）；
  - `operationId`：路由名（`api.usercenter.users.index`）；
  - 路径参数 `{id}` → `parameters[in=path]`；
  - `responses`：恒有 200（注明 http_code/status 信封约定）；`auth:` 路由补
    401、`permission:` 路由补 403；
  - `security`：`auth:api` 路由声明 `bearerAuth`（JWT），文档级
    `components.securitySchemes` 自动登记。
- **FormRequest 校验规则 → Schema**（反射控制器方法签名取 FormRequest 类，
  控制台环境直接实例化调用 `rules()`，失败降级为无 schema）：
  - GET 请求 → `parameters[in=query]`；写方法 → `requestBody[application/json]`；
  - 类型映射：string/integer/number/boolean/array；`max/min` → maxLength/
    minLength（数值型 → maximum/minimum）；`email/uuid/date` → format；
    `regex` → pattern（去定界符）；`in:` 与 `Enum` 规则 → enum（整型枚举取整数）；
    `digits` → 定长；`nullable/sometimes` → 非必填；
  - 嵌套字段：`a.b` → 对象属性，`a.*` → 数组 items（如
    `config.sign_name`、`config.templates.*`）；
  - 文件字段（`file/image/mimes`）：`format: binary`，请求体自动切换为
    `multipart/form-data`（如二维码识别 `qr-codes/decode`）；
  - `unique/exists/different` 等规则无直接 schema 语义，忽略。
- 模块路径取**模块 kebab 名**（base-tool、user-center）——与模块 URL 前缀
  （`api/v1/base-tool`）及需求方整理的 `.requirements/md/modules/{kebab}`
  目录口径一致；输出根目录可经 `config('basetool.api_docs.base_dir')` 调整。
- 输出 JSON：`JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`。

## 本次生成的文档

| 模块 | 文件 | 规模 |
| --- | --- | --- |
| baseTool | `.requirements/md/modules/base-tool/api.json` | 11 路径 / 15 操作 |
| userCenter | `.requirements/md/modules/user-center/api.json` | 17 路径 / 27 操作 |

（增量文档按需生成，本轮运行增量无新增接口，未保留空的 api-new.json。）

## 已知限制

- 响应体仅声明状态码与说明（信封约定），不生成逐端点的响应数据结构 schema；
- `unique/exists` 等数据库相关校验规则不体现于 schema（属服务端校验语义）；
- 以控制器 PHPDoc 为摘要来源，闭包路由仅有 operationId（本项目模块路由均
  为控制器路由）。

## 测试验证

`tests/Feature/BaseTool/ApiDocsCommandTest.php`（12 用例 / 79 断言）：

| 用例 | 覆盖点 |
| --- | --- |
| full 生成 | openapi 3.0.3、路径/方法键小写、路径参数、PHPDoc 摘要、operationId、tags |
| 请求体翻译 | 类型/长度/枚举/嵌套对象/数组元素/required 集合（StoreSmsPlatformRequest） |
| 文件上传 | multipart/form-data + format binary + 允许格式说明（qr-codes/decode） |
| 快照标识 | x-full-snapshot 含路由身份列表 |
| 增量 | 无基准报错；新增路由仅入 api-new.json 且全量不变；无新增时 paths 为空 |
| 模块代码 | 大小写不敏感（USERCENTER）；未知模块报错 |
| 类型参数 | 非法值报错；中文别名（增量/全量）可用 |
| userCenter 文档 | bearerAuth 安全声明、401/403 响应、query 参数、登录端点无 security |

全量套件：`php artisan test` → 149 用例 / 613 断言通过；Pint 通过。

## 变更文件清单

| 文件 | 变更 |
| --- | --- |
| `Modules/BaseTool/app/Console/GenerateApiDocsCommand.php` | 新增命令（module:make-command 生成后实现） |
| `Modules/BaseTool/app/Services/ApiDocsService.php` | 新增文档生成服务 |
| `Modules/BaseTool/app/Providers/BaseToolServiceProvider.php` | 注册命令 |
| `Modules/BaseTool/config/config.php` | api_docs 配置（base_dir / openapi_version） |
| `tests/Feature/BaseTool/ApiDocsCommandTest.php` | 功能测试 |
| `.requirements/md/modules/{base-tool,user-center}/api.json` | 生成的文档产物 |
| `.requirements/md/modules/base-tool/api-docs.md` | 本记录 |
