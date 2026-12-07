# 需求3 分析：.claude/rules/ 目录

> 日期：2026-12-03
> 需求来源：`.requirements/info/ai.txt` 需求3（第六项）
> 本文基于 2026-12-03 需求调整（**取消多商户、引入 nwidart/laravel-modules**）后的现状撰写。

## 一、目录定位与生效机制

`.claude/rules/` 是 Claude Code 的**项目规则目录**：每个 `.md` 文件是一条独立规则，frontmatter 可带 `globs:`（gitignore 风格相对路径模式）。加载规则：

- **无 frontmatter → 全局生效**（每个会话常驻上下文）；
- **带 globs → 仅当操作目标匹配路径时生效**。

这种"分域 + 路径作用域"设计让规则总量可以很大，实际注入的只有相关部分，省上下文。

与两个"邻居"的分工：`CLAUDE.md` 管 Laravel 通用基线（怎么写 Laravel）；本目录管**项目架构约定**（多模块/多库系统怎么组织，人工维护，Boost 不触碰）；`.ai/rules/`（Boost 管理，暂无内容）管动态沉淀。

当前 **4 个规则文件**（旧版 5 个——`multi-tenant.md` 已随"取消多商户"的需求调整删除）：项目两大特征各一条 + API 契约一条 + 测试一条。

## 二、各文件详解

### 1. multi-module.md（全局生效）—— nwidart 模块化法（全文重写）

- **模块定位**：根目录 `Modules/<Name>/`（StudlyCase 单数）；命名空间按各模块自己的 `composer.json` PSR-4（`Modules\<Name>\` → `app/` + `Database\Factories/Seeders`），由 `wikimedia/composer-merge-plugin` 合并进根自动加载器。
- **创建**：`php artisan module:make <Name> --api --no-interaction`（确定性脚手架；自动启用 + 自动 dump-autoload）；**禁止**在 `bootstrap/providers.php` 注册模块 provider（nwidart 经 `module.json` 自动发现）；生成目录形态由 `config/modules.php` 的 `paths.generator` 控制（前端噪音已关，不许重开）；生成后规范化路由文件并删除多余 `routes/web.php`。
- **标准布局**：`app/Http/Controllers|Requests|Resources`、`app/Models`、`app/Services`、`app/Providers/<Name>ServiceProvider + RouteServiceProvider`、`config/`、`database/{factories,migrations,seeders}`、`routes/api.php`、模块级 `composer.json`/`module.json`。
- **Provider 机制**：`<Name>ServiceProvider` 继承 `Nwidart\Modules\Support\ModuleServiceProvider`（声明 `$name`/`$nameLower`/`$providers`）；`RouteServiceProvider::mapApiRoutes()` 把路由文件挂在 `Route::middleware('api')->prefix('api')` 下，路由文件内只补 `auth:sanctum` + `prefix('v1/<kebab>')`，最终 URL `/api/v1/<kebab>/<plural>`。
- **生命周期**：`module:list/enable/disable`，状态存根目录 `modules_statuses.json`（**提交 git**）；删除用 `module:delete --force` 后补 dump-autoload。
- **Composer 铁律**：永不手改根 composer.json 的 autoload；模块 composer.json 变更后跑 `composer dump-autoload`。
- **边界规则**（承袭旧版）：跨模块只走对方 Service/DTO；全局能力放根 `app/`；测试镜像在根 `tests/Feature/<Name>/`。

### 2. multi-database.md（全局生效）—— 多库法（路径与命令更新，连接约定承袭）

- **连接命名**：核心 = 默认连接（MySQL）；每模块 `mod_<snake>`，专用 env `MOD_<NAME>_DB_*`（驱动可异构）。
- **强制项**：模块模型/迁移**必须**声明 `$connection`；并新增说明**为何强制**——nwidart 的 `ModuleServiceProvider::boot()` 会自动 `loadMigrationsFrom` 已启用模块的迁移，全局 migrator 能看到它们，逐迁移的 `$connection` 是"无论谁执行都落对库"的兜底。
- **迁移命令**（本次更新）：规范形式 `php artisan module:migrate <Name> --database=mod_<snake>`，状态用 `module:migrate-status`；同时保留原生等价形式 `migrate --database=... --path=Modules/<Name>/database/migrations`（测试引导用）；核心表照旧全局 `migrate`。
- **跨库铁律**（承袭）：无跨库物理外键（id/ULID 列 + 索引，Service 层保完整性）；无跨库 JOIN；裸 `Schema::`/`DB::table()` 禁止；测试把模块连接切内存 sqlite 走 phpunit env，不改 config 默认。

### 3. laravel-api.md（globs：`Modules/*/app/Http/**`、`Modules/*/routes/**`、`routes/**`）—— API 契约法

- **路由**：端点都在模块 `routes/api.php`，由 RouteServiceProvider 挂 `api/`；路由文件内 `auth:sanctum` + `v1/<kebab>`（**旧版的 `merchant.resolve` 中间件已随需求取消删除**）；RESTful 命名、嵌套一层；命名路由（带 `api.` 前缀）；破坏性变更开 v2 不改 v1。
- **分层**（承袭）：薄控制器（FormRequest 进 → 一个 Service 方法 → Resource 出，禁 Eloquent）；写操作必 FormRequest（信框架 422 自动渲染）；Service 管业务与单库事务；Resource 管实体响应（分页保持 `data/links/meta`）。
- **响应信封（本次新增一节）**：`app/Http/Middleware/NormalizeApiResponse` 全局 prepend，作用于一切 `api/*` 响应（含异常渲染）——HTTP 码收敛为 **200/401/403/404/500**（其余 5xx→500、余者→200），原始码存 body 的 `http_code`，`status` 字段 0=原 2xx/1=其余；测试必须按信封断言；业务层不得再自行折腾状态码。
- **错误与认证**（承袭）：不吞异常；业务异常在 `bootstrap/app.php` `withExceptions()` 映射（示例已从商户异常换成通用域冲突异常）；`api/*` 恒 JSON 不重定向；Sanctum 无状态令牌；token/密钥不入日志响应。

### 4. testing.md（globs：`tests/**`、`database/factories/**`、`Modules/*/database/**`）—— 测试法

- **结构**（更新）：模块测试在**根** `tests/Feature/<Name>/`（模块内测试目录已在配置层禁用）；`make:test` 生成。
- **多库测试**（路径更新）：RefreshDatabase；连接经 phpunit env 切内存 sqlite；模块迁移在 setUp 显式跑 `artisan migrate --database=mod_<name> --path=Modules/<Name>/database/migrations --realpath`。
- **信封断言（新增）**：给出 422 场景的标准断言写法（`assertOk()->assertJson(['http_code' => 422, 'status' => 1])->assertJsonValidationErrorFor(...)`），指向既有范式 `tests/Feature/ApiResponseNormalizationTest.php`。
- **工厂**（更新）：模块工厂在 `Modules/<Name>/database/factories/`（命名空间 `Modules\<Name>\Database\Factories`），**模型必须覆写 `newFactory()`**（HasFactory 默认猜 `Database\Factories\...`，模块里不存在）；**旧版 `forMerchant()` state 要求已删除**。
- **覆盖铁律（更新）**：每端点三用例（happy / 422 / 401）——**旧版第四项"跨商户拒绝"已随需求取消删除**；跑法与"禁止删测试换绿"承袭。

## 三、规则间的作用域叠加示意

| 操作对象 | 生效的规则 |
|---|---|
| 写 `Modules/Order/app/Models/Order.php` | multi-module + multi-database |
| 写 `Modules/Order/routes/api.php` | multi-module + multi-database + laravel-api |
| 写 `Modules/Order/database/factories/OrderFactory.php` | multi-module + multi-database + testing |
| 写 `tests/Feature/Order/...` | testing |
| 改 `config/database.php` | multi-module + multi-database |

## 四、本次需求调整带来的变化汇总

| 文件 | 变化 |
|---|---|
| multi-module.md | 全文重写为 nwidart 机制（根 Modules/、module:make、自动发现、启停、merge-plugin） |
| multi-database.md | 路径/命令更新（module:migrate 族），新增"全局 migrator 可见性 → $connection 强制"说明 |
| multi-tenant.md | **删除**（多商户需求取消；代码本就未落地，无清理负担） |
| laravel-api.md | 去 merchant.resolve；挂载机制改述；新增 NormalizeApiResponse 信封一节 |
| testing.md | 三用例；模块工厂 + newFactory()；信封断言；迁移路径更新 |
