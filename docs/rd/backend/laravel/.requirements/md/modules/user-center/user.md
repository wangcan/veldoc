# 用户中心模块（userCenter）— 基础需求与用户相关需求实施记录

- 需求来源：`.requirements/develop/user-center/task.txt`（模块总述 + 基础需求 + 用户相关需求）
- 实施日期：2026-12-07
- 实施分支：`base`
- 权限相关实施记录：另见 `.requirements/md/develop/user-center/permission.md`
- 本轮明确忽略（`.requirements/develop/do_not_process.txt`）：产品功能分析反推文档、
  Swagger 接口文档、用户直授权限的合并分配接口描述。其中「用户角色分配」为
  「管理维护管理员」必需能力，按整体同步（PUT 语义）实现，行为与延后描述
  一致（先收回全部再授予提交项，空数组=无角色）。

## 需求内容回顾

模块总述：用户中心模块 userCenter；仅 API 接口、不做模板渲染；管理维护项目用户、
管理员、角色、菜单、权限；使用基于 MySQL 的基础数据库 `DB_DATABASE=online_passport`。

基础需求：

1. 用 nwidart/laravel-modules 新增用户中心模块 userCenter；
2. 用户认证使用 JWT。

用户相关需求：

1. 账号字段 `name`，唯一索引，name+password 登录；
2. 手机号字段 `mobile`，允许为空，非空值全表唯一；支持中国大陆手机号验证码登录；
3. `email` 字段，允许为空，非空值全表唯一；
4. 删除标记位：=1 时用户不能登录，状态/角色/权限保留；被删除时 name、非空
   email、mobile 通过加后缀做特殊标记（唯一性保持的同时释放原值）；
5. token_version 令牌版本管理（签发写入 Payload / 验证比对 / 改密码 +1）。

## 模块创建

```sh
php artisan module:make UserCenter --api --no-interaction
```

生成后按项目规范归一化：

- `routes/api.php` 重写为 `Route::prefix('v1/user-center')` 分组（最终 URL
  `/api/v1/user-center/*`，路由名 `api.usercenter.*`）；
- 删除生成的 `routes/web.php` 并从 `RouteServiceProvider` 移除 `mapWebRoutes()`
  （API-only 模块）；
- `UserCenterServiceProvider::boot()` 注册 super_admin 的 `Gate::before`
  全量放行（详见 permission.md）；
- 模块状态写入 `modules_statuses.json`（Enabled），provider 由 nwidart 经
  `module.json` 发现，未在 `bootstrap/providers.php` 注册。

## 引入的依赖（需求明确要求）

| 包 | 版本 | 用途 |
| --- | --- | --- |
| `php-open-source-saver/jwt-auth` | ^2.10（v2.10.0） | JWT 认证（tymon/jwt-auth 维护分支，Laravel 13 兼容） |
| `spatie/laravel-permission` | ^6（6.25.0） | 角色权限基础引擎（见 permission.md） |

## 数据库接线（模块总述：基础库 online_passport）

- `config/database.php` 新增 `mod_user_center` 连接：各配置项缺省回退到基础连接的
  `DB_*` 变量（`MOD_USER_CENTER_DB_DATABASE` 缺省 → `env('DB_DATABASE', 'online_passport')`）。
  不单独配置时用户中心表与核心表同库；单独配置可独立成库。`.env.example` 已补键。
- **表名统一 `system_` 前缀**（`system_users` 等）：基础库中已存在框架骨架迁移建出的
  `users` 表，模块表避开通用名，同时与 ruoyi-vue-pro 命名对齐。模型因此显式声明
  `protected $table`（`system_users`），避免 Eloquent 按类名猜测成 `users`。
- **根层身份模型退役**：用户身份归 userCenter 模块所有（多模块规范「业务能力不散落
  根 app/ 层」），删除框架骨架的 `app/Models/User.php`、`UserFactory` 与
  `0001_01_01_000000_create_users_table` 迁移（该迁移建 users/password_reset_tokens；
  会话已禁用、密码重置走新流程，均不再使用）。`config/auth.php` 的 users
  provider 指向 `Modules\UserCenter\Models\User`。开发库 online_passport 中旧的
  `users` 物理表未删除（无业务引用，如需清理可手工 DROP）。
- 迁移命令：`php artisan module:migrate UserCenter --database=mod_user_center --no-interaction`
  （本机已执行，4 张表见下）。测试环境（`phpunit.xml`）：
  `MOD_USER_CENTER_DB_DRIVER=sqlite` + `MOD_USER_CENTER_DB_DATABASE=:memory:`，
  `tests/TestCase.php` 的 `$connectionsToTransact` 增加 `mod_user_center`。

## JWT 认证（基础需求 2）

- 守卫：`config/auth.php` 新增 `guards.api`（driver `jwt`，provider `users`）并设为
  默认守卫；模块受保护端点走 `auth:api`。
- 配置：`php artisan jwt:secret` 生成 `JWT_SECRET` 写入本地 `.env`（`.env.example`
  仅留占位）；`config/jwt.php` 两个定制：
  - `required_claims` 追加 `token_version`（缺声明的令牌直接判非法）；
  - `persistent_claims` 追加 `token_version`（刷新令牌时版本声明沿用，新令牌
    仍可通过版本比对）。
- 令牌能力：登录签发（`auth()->login`）、`/auth/refresh` 刷新（旧令牌进黑名单）、
  `/auth/logout` 登出（拉黑当前令牌）；黑名单走 CACHE_STORE。
- 登录端点均返回 `AuthTokenResource`：`{token, token_type: Bearer, expires_in, user}`。
- **认证失败返回 401 JSON**（附带修复）：JWT 认证落地后实测发现，未认证的普通
  HTTP 请求（不带 `Accept: application/json`）会被框架 `Authenticate` 中间件
  急切求值 `route('login')`（本项目 API-only、无该路由）抛
  `RouteNotFoundException` → 500。已在 `bootstrap/app.php` 增加
  `$middleware->redirectGuestsTo(fn () => null)`：认证失败一律不重定向，由
  异常层按既有 `shouldRenderJsonWhen`（api/*）渲染 401 JSON（信封
  `http_code: 401, status: 1`）。注：该行为与 do_not_process.txt 中延后的
  「认证失败 401」描述重合，属 JWT 认证落地必需的最小修复（测试用例发送
  Accept 头所以未暴露；真实 curl 已验证）。

## 用户表（system_users）

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| id | bigint AI | 主键 |
| name | varchar(100) unique | 账号（全表唯一；name+password 登录；列宽含删除后缀余量） |
| mobile | varchar(64) nullable unique | 手机号（非空值全表唯一；限中国大陆；列宽含删除后缀余量） |
| email | varchar(320) nullable unique | 邮箱（非空值全表唯一；列宽含删除后缀余量） |
| nickname | varchar(64) nullable | 昵称/显示名 |
| password | varchar(255) | bcrypt（模型 `hashed` cast） |
| status | varchar(16) | `enabled` / `disabled`，默认 enabled |
| is_deleted | tinyint(1) | 删除标记位（默认 0） |
| token_version | int unsigned | 令牌版本（默认 0） |
| created_at / updated_at | timestamp | - |

「非空唯一」实现：mobile/email 的普通唯一索引（MySQL/SQLite 唯一索引允许多个
NULL，即非空值才参与唯一性）；请求校验 `Rule::unique('mod_user_center.system_users',
...)` 与索引一致。

## 删除标记位（需求 4）

实现：`UserService::delete()`（标记删除，非物理删除）：

- `is_deleted` 置 1；**状态、角色、权限保留**（不触发 Eloquent delete 事件，
  `system_user_roles` 关系行原样保留）；
- name、非空 email、mobile 追加后缀 `#del#{id}#{YmdHis}`（如
  `bob` → `bob#del#12#20261207153000`）：唯一索引上的旧值被改写 → 原账号/
  邮箱/手机号释放给新用户复用（测试验证删除后同名新建 201），同时保留删除
  痕迹（含用户 id 与删除时间）；后缀含 id，天然全局唯一。**列宽按
  「原值 + 后缀（最长约 32 字符）」预留**（name 100 / mobile 64 / email 320）——
  列宽不足时 MySQL strict 模式会让删除直接报 Data too long（sqlite 测试不暴露，
  已在开发库 MySQL 实测删除含手机号用户通过）；
- **删除同时 `token_version + 1`**：用户已签发的令牌即刻失效（版本比对拒绝），
  「不能登录」即时生效而非等待令牌 TTL 过期；
- 已删除用户禁止登录：登录查询按 `is_deleted=false` 过滤（账号密码登录按
  「账号或密码错误」、手机号登录按「账号不存在」返回 401，不泄露删除状态）；
- 已删除用户的写操作（更新/再次删除/改密/分配角色）拒绝：`UserDeletedException`
  → HTTP 409（经响应信封以 `http_code` 透出）；
- 列表默认只显示未删除用户，`include_deleted=true` 可查看全部。

## token_version 令牌版本管理（需求 5）

- **签发**：`User::getJWTCustomClaims()` 把当前 `token_version` 写入 JWT Payload。
- **验证**：`EnsureTokenVersionMatches` 中间件（`auth:api` 之后）显式解析当前请求的
  Bearer 令牌，除签名/过期时间（守卫已完成）外比对 Payload 版号与用户当前数据，
  不一致直接拒绝（401）。中间件以令牌 `sub` 反查用户并同步守卫与请求用户，使
  每个请求的用户与令牌严格对应（不受长驻进程/测试进程内守卫缓存状态影响；
  解析失败如被拉黑令牌亦按 401 拒绝）。
- **改密码 +1**：
  - 当前用户自改（`PUT /auth/password`）：校验旧密码 → 新密码落库 →
    `token_version + 1` → 签发携带新版本的令牌返回；旧令牌即刻失效
    （测试验证旧令牌 401、新令牌 200）。
  - 管理员重置（`PUT /users/{user}/password`）：`token_version + 1`，用户旧令牌
    全部失效。
  - 删除用户（`DELETE /users/{user}`）同样 +1（见上「删除标记位」）。
- 刷新令牌（`/auth/refresh`）沿用版本声明（persistent_claims）：正常刷新前后版本
  一致可通过；改密后旧令牌无法借刷新续命（中间件先行拒绝）。

## 手机号验证码登录（需求 2 后半）

- 校验：`^1[3-9]\d{9}$`（中国大陆手机号）+ 6 位验证码；
- 验证码发送复用 baseTool 模块开放端点
  `POST /api/v1/base-tool/sms/verification-codes`（`scene=login`）；
- 校验经跨模块服务调用 `BaseTool\Services\SmsService::verifyCode`（命中即失效，
  一次性；冷却与平台配置由 baseTool 承担）——符合「跨模块调用走对方 Service」约定；
- **先校验验证码、再查用户**：未持有该手机号有效验证码的调用方无法探测手机号
  是否已注册（防账号枚举）；
- 验证码错误 / 手机号未注册（持有有效验证码时）/ 用户被删除（手机号已加后缀
  查不到）→ 401。

## API 端点（认证与用户部分，`php artisan route:list --path=api/v1/user-center`）

| 方法 | 路径 | 说明 | 保护 |
| --- | --- | --- | --- |
| GET | `/api/v1/user-center/ping` | 健康检查 | 开放 |
| POST | `/api/v1/user-center/auth/login` | 账号+密码登录 | 开放 |
| POST | `/api/v1/user-center/auth/mobile-login` | 手机号+短信验证码登录 | 开放 |
| POST | `/api/v1/user-center/auth/refresh` | 刷新令牌（旧令牌拉黑） | auth + 版本 |
| POST | `/api/v1/user-center/auth/logout` | 登出（拉黑当前令牌） | auth + 版本 |
| GET | `/api/v1/user-center/auth/me` | 当前用户（角色+有效权限） | auth + 版本 |
| GET | `/api/v1/user-center/auth/menus` | 当前用户导航菜单树 | auth + 版本 |
| PUT | `/api/v1/user-center/auth/password` | 自改密码（版本 +1，返回新令牌） | auth + 版本 |
| GET/POST | `/api/v1/user-center/users` | 用户列表 / 新建 | + `permission:system:user:list/create` |
| GET/PUT/DELETE | `/api/v1/user-center/users/{user}` | 详情 / 更新 / 标记删除 | + `permission:system:user:query/update/delete` |
| PUT | `/api/v1/user-center/users/{user}/password` | 管理员重置密码（版本 +1） | + `permission:system:user:update-password` |
| PUT | `/api/v1/user-center/users/{user}/roles` | 角色整体同步（空=收回全部） | + `permission:system:permission:assign-user-role` |

（角色/菜单端点见 permission.md。）

## 验证

- 代码审计（api-reviewer）后修复：删除后缀列宽溢出（MySQL strict 下删除即 500，
  sqlite 测试不暴露）、手机号登录账号枚举（改为先验验证码再查用户）、删除用户
  即刻吊销已签发令牌（删除时 token_version +1）；
- 功能测试：`tests/Feature/UserCenter/` 共 81 个用例（认证 20 / 令牌版本 6 /
  用户 23 / 角色 14 / 菜单 15 / 权限系统种子 3），含每个端点的成功、
  验证 422、未认证 401、无权限 403 用例与响应信封（http_code/status）断言；
- 全量套件：`php artisan test` → 137 通过 / 534 断言（baseTool 与既有用例不受影响）；
- 迁移与连接：`php artisan module:migrate-status UserCenter --database=mod_user_center`
  全部 Ran；`config:show database.connections.mod_user_center` → mysql / online_passport；
- 代码风格：`vendor/bin/pint --dirty` 通过。

## 变更文件清单（用户/认证相关）

| 文件 | 变更 |
| --- | --- |
| `Modules/UserCenter/`（app、routes、database） | 新建模块（详见上文与 permission.md） |
| `config/auth.php` | api 守卫（jwt driver）设为默认；provider 指向模块 User 模型 |
| `config/jwt.php` | 发布 + required_claims / persistent_claims 追加 token_version |
| `config/database.php`、`.env.example`、`.env` | mod_user_center 连接 + JWT_SECRET |
| `bootstrap/app.php` | 用户中心业务异常渲染（401/409）+ spatie 中间件别名 + 认证失败不重定向（401 JSON） |
| `phpunit.xml`、`tests/TestCase.php` | 模块 sqlite 内存库 + 测试 JWT 密钥 |
| `app/Models/User.php`、`database/factories/UserFactory.php`、`0001_01_01_000000_create_users_table.php` | 删除（身份归模块，见「数据库接线」） |
| `tests/Feature/UserCenter/` | 功能测试 |
| `.requirements/md/develop/user-center/user.md` | 本记录 |
