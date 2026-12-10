# 用户中心模块 — 管理员/角色/权限实施记录（spatie + ruoyi-vue-pro 改造）

- 需求来源：`.requirements/develop/user-center/task.txt`（管理员、角色、权限相关需求）
- 实施日期：2026-12-07
- 用户/认证/JWT 实施记录：另见 `.requirements/md/develop/user-center/user.md`
- 参考代码：`/data/java/ruoyi-vue-pro/`（yudao，SQL 取自 `sql/mysql/ruoyi-vue-pro.sql`，
  权限判定逻辑取自 `yudao-module-system` 的 `PermissionServiceImpl` / `RoleServiceImpl` /
  `MenuServiceImpl` 与 `MenuTypeEnum` / `RoleTypeEnum` / `DataScopeEnum`）

## 需求内容回顾

1. 引入 `spatie/laravel-permission`，提供完整的角色权限系统；
2. 在基础角色权限功能之上，比照 ruoyi-vue-pro 后台角色权限模块改造权限系统；
3. 创建超级管理员：手机号 13811974106、账号 superadmin、密码 123456，拥有全部
   后台权限。

## 总体设计：spatie 为引擎，ruoyi 为模型

spatie/laravel-permission 6.25 提供 RBAC 基座（角色/权限、用户↔角色、角色↔权限、
用户直授权限、Gate/can 检查、缓存）。在其之上按 ruoyi-vue-pro 的后台模型改造：

**核心改造点：菜单成为权限的载体（menu-as-permission-node）。**

ruoyi 的权限标识挂在 `system_menu`（按钮节点）上、角色授权即授予菜单树；
spatie 的权限是独立的 `permissions` 表。本项目把两者接起来：

```
system_menus（ruoyi system_menu：目录1/菜单2/按钮3 树）
   │ 按钮节点 permission = 权限标识（system:user:list …）
   ▼ MenuService 增删改菜单时同步登记
system_permissions（spatie permissions：权限标识登记表）
   ▲ RoleService::syncMenus 挂载菜单后派生（并集）
system_role_menus（ruoyi system_role_menu：角色↔菜单授权）
system_role_permissions（spatie role_has_permissions：派生态，不直接维护）
system_user_roles（spatie model_has_roles ≈ ruoyi system_user_role）
system_user_permissions（spatie model_has_permissions：用户直授权限）
system_roles（spatie roles + ruoyi system_role 业务字段）
```

角色权限**完全由菜单授权派生**（比照 ruoyi）：角色挂载哪些菜单，其权限集合就是
这些菜单上权限标识的并集（`MenuService::recomputeRolePermissions` 整体重算）；
菜单删除/按钮换绑权限标识时，受影响角色自动重算，孤儿标识从登记表移除（连带
清理角色/用户授权）。

### 概念映射表（ruoyi → 本项目）

| ruoyi-vue-pro | 本项目（spatie 基座上的实现） |
| --- | --- |
| `system_role.code`（super_admin 等角色标识） | spatie `system_roles.name`（唯一键含 guard） |
| `system_role.name`（角色名称/显示名） | `system_roles.display_name` |
| `system_role` 的 sort/status/type(内置/自定义)/remark | 同名扩展列（type 1内置 2自定义） |
| `system_menu`（1目录 2菜单 3按钮树） | `system_menus`（结构字段一致，见下表） |
| `system_menu.permission`（按钮权限标识） | 菜单 `permission` 列 + `system_permissions` 登记表一一对应 |
| `system_role_menu`（角色授权=授菜单树） | `system_role_menus` 透视表 + 派生 `system_role_permissions` |
| `system_user_role` | `system_user_roles`（spatie model_has_roles） |
| super_admin 代码旁路（PermissionServiceImpl） | `Gate::before`（UserCenterServiceProvider::boot） |
| 内置角色保护（RoleServiceImpl 拒改删 super_admin） | `RoleProtectedException`（409） |
| 部门/岗位/数据范围（data_scope、system_dept） | **未引入**（本项目无部门子系统，数据范围无落点；见「与 ruoyi 的差异」） |
| 租户（tenant_id、system_tenant） | 未引入（单租户） |

### system_menus（比照 ruoyi system_menu）

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| id / name / sort / remark | - | 菜单ID / 菜单名称 / 显示顺序 / 备注 |
| permission | varchar(100) nullable unique | 权限标识（如 system:user:list）；按钮(3)必填，非空全表唯一 |
| type | tinyint | 1目录 2菜单 3按钮（`MenuType` 枚举） |
| parent_id | bigint nullable index | 父菜单ID（null=根；ruoyi 用 0，此处可空更 Laravel 惯例） |
| path / icon / component / component_name | varchar | 路由地址 / 图标 / 组件路径 / 组件名（keep_alive 依赖） |
| visible / keep_alive / always_show | tinyint(1) | 是否可见 / 是否缓存 / 是否总是显示 |
| status | varchar(16) | enabled / disabled（沿用 baseTool 模块状态字段风格） |

### 权限标识命名（比照 ruoyi 的 `system:*` 约定）

`{module}:{resource}:{action}`，本模块种子：

- 用户：`system:user:list / query / create / update / delete / update-password`
- 角色：`system:role:list / query / create / update / delete`
- 菜单：`system:menu:list / query / create / update / delete`
- 授权动作：`system:permission:assign-user-role`、`system:permission:assign-role-menu`
  （比照 ruoyi 的 `assign-user-role` / `assign-role-menu` 动词）

## spatie 接线（配置与迁移）

- `config/permission.php`（`vendor:publish` 后定制）：
  - `models.permission/role` → `Modules\UserCenter\Models\Permission / Role`
    （扩展 spatie 模型绑定 `mod_user_center` 连接）；
  - `table_names` → `system_roles / system_permissions / system_user_roles /
    system_user_permissions / system_role_permissions`（system_ 前缀避免占用共享
    基础库的通用表名）；
  - `teams` 关闭（单租户）。
- 官方迁移移植到 `Modules/UserCenter/database/migrations/2026_12_07_100100_create_permission_tables.php`：
  `$connection = 'mod_user_center'`、表名写死、system_roles 扩展 ruoyi 字段、
  不建物理外键（与 baseTool 模块迁移风格一致，完整性由包与服务层维护）。
- 中间件别名（`bootstrap/app.php`）：`role` / `permission` / `role_or_permission`
  → spatie 中间件；模块路由用 `permission:system:user:list` 等保护。
- 守卫：全部角色/权限 `guard_name = 'api'`（与 JWT 守卫一致）。

## 超级管理员（需求 4）

- 种子：`SuperAdminUserSeeder` —— 账号 `superadmin`、手机号 `13811974106`、
  密码 `123456`（bcrypt 落库）、昵称「超级管理员」，分配 `super_admin` 角色
  （幂等 firstOrCreate）。
- 角色种子：`super_admin`（内置 type=1，显示名「超级管理员」）。**不逐项分配权限**：
  权限检查经 `Gate::before` 全量放行（比照 ruoyi 的 super_admin 代码旁路），
  `can('system:user:list')`、`can('任意未登记标识')` 均为 true；
  super_admin 角色本身禁止修改/删除（`RoleProtectedException`，比照 ruoyi
  RoleServiceImpl 的保护）。
- 菜单种子：`MenuSeeder`（比照 ruoyi system 模块菜单子集）—— 系统管理（目录）
  → 用户/角色/菜单管理（菜单）→ 18 个操作按钮（携带上表权限标识并同步登记），
  幂等 firstOrCreate。

## API 端点（角色/菜单部分）

| 方法 | 路径 | 说明 | 保护 |
| --- | --- | --- | --- |
| GET/POST | `/api/v1/user-center/roles` | 角色列表 / 新建 | `system:role:list/create` |
| GET/PUT/DELETE | `/api/v1/user-center/roles/{role}` | 详情 / 更新 / 删除 | `system:role:query/update/delete` |
| PUT | `/api/v1/user-center/roles/{role}/menus` | 菜单整体同步（派生权限） | `system:permission:assign-role-menu` |
| GET | `/api/v1/user-center/roles/{role}/menus` | 已授权菜单 id 回显 | `system:role:query` |
| GET/POST | `/api/v1/user-center/menus` | 菜单树列表（过滤）/ 新建 | `system:menu:list/create` |
| GET/PUT/DELETE | `/api/v1/user-center/menus/{menu}` | 详情 / 更新（防环）/ 删除 | `system:menu:query/update/delete` |
| PUT | `/api/v1/user-center/users/{user}/roles` | 用户角色整体同步 | `system:permission:assign-user-role` |

行为要点：

- 角色删除：super_admin 拒绝（409）；仍有用户持有该角色时拒绝（409，提示数量）；
  允许时清理菜单授权与派生权限；
- 菜单删除：有子节点拒绝（409）；父级换绑防自身/后代成环（409）；删除按钮节点
  时解除角色挂载并重算其权限，权限标识不再被任何菜单引用即从登记表移除
  （连带用户直授权限——菜单是权限标识的唯一登记来源）；
- 菜单新建/更新校验：按钮必填权限标识、目录/菜单必填路由地址、权限标识全表
  唯一且符合 `a:b:c` 格式；
- `GET /auth/menus`：当前用户导航树（启用目录/菜单节点；super_admin=全部，
  普通用户=其启用角色被授予的菜单）。

## 与 ruoyi-vue-pro 的差异（明确取舍）

| 差异 | 原因 |
| --- | --- |
| 无部门（system_dept）/岗位（system_post）/数据范围（data_scope） | 本项目无部门子系统，行级数据范围无落点；如后续引入部门，可在 `system_roles` 追加 data_scope 列并实现查询过滤 |
| 无租户（tenant_id / system_tenant） | 单租户部署 |
| 无 ruoyi 的 `system_user_post`、登录 IP/时间、头像、性别等字段 | 用户字段按需求最小集（name/mobile/email/nickname/password/status/is_deleted/token_version） |
| 软删策略：ruoyi 用 `deleted bit` + 复合唯一索引（含 update_time）释放账号 | 本项目按需求用删除标记位 + 唯一值加后缀（见 user.md），语义更显式 |
| 菜单排序树接口：`GET /menus` 一次返回全树（ruoyi 分 list/tree 简化接口） | 单接口承担管理树与角色授权回显；`/auth/menus` 为个人导航树 |
| 角色禁用状态不参与 spatie 权限判定 | spatie 的 can() 检查不含角色 status 过滤（已知限制）：禁用角色仍向已持有用户授予权限，需配合收回菜单或删除角色；已在计划中评估后续在角色查询侧过滤 |

## 验证

- `tests/Feature/UserCenter/RoleApiTest.php`（14 用例）：CRUD、super_admin 保护、
  占用保护、菜单授权派生权限（含空数组收回全部、未挂载按钮不派生、用户经角色
  `can()` 生效）；
- `tests/Feature/UserCenter/MenuApiTest.php`（15 用例）：树形结构、类型校验、
  权限标识登记、防环、删除级联（角色权限重算、孤儿标识清理、用户直授权限连带）；
- `tests/Feature/UserCenter/PermissionSystemTest.php`（3 用例）：模块种子整体行为
  —— superadmin 按 123456 登录并通过全部 permission 中间件（Gate::before）、
  菜单树/按钮标识断言、仅授权 `system:user:list` 的角色用户列表放行而角色列表
  403 / 新建用户 403；
- 全量：`php artisan test` → 137 用例 / 534 断言通过；
- `php artisan route:list --path=api/v1/user-center` → 27 条（41 条为含 baseTool
  的 api 总数）。

## 变更文件清单（权限相关）

| 文件 | 变更 |
| --- | --- |
| `Modules/UserCenter/app/Models/{Role,Permission,Menu}.php` | spatie 扩展模型 + 菜单模型 |
| `Modules/UserCenter/app/Enums/MenuType.php` | 菜单类型枚举（1/2/3） |
| `Modules/UserCenter/app/Services/{RoleService,MenuService}.php` | 角色/菜单管理与权限派生 |
| `Modules/UserCenter/app/Http/{Controllers,Requests,Resources}/…` | 角色/菜单端点链路 |
| `Modules/UserCenter/database/migrations/2026_12_07_100100_create_permission_tables.php` 等 | spatie 表 + 菜单/角色菜单表 |
| `Modules/UserCenter/database/seeders/{RoleSeeder,MenuSeeder,SuperAdminUserSeeder,UserCenterDatabaseSeeder}.php` | 种子（幂等） |
| `Modules/UserCenter/app/Providers/UserCenterServiceProvider.php` | Gate::before super_admin 放行 |
| `config/permission.php`、`bootstrap/app.php` | spatie 模型/表名映射、中间件别名、异常渲染 |
| `tests/Feature/UserCenter/` | 功能测试 |
| `.requirements/md/develop/user-center/permission.md` | 本记录 |

---

# 第二轮：对齐 ruoyi-vue-pro 权限系统（2026-12-09）

- 需求来源：`.requirements/modules/user-center/task.php`（当前角色、权限、管理员、
  管理员鉴权功能不够完善，需要进一步调整优化；排除多租户，其余尽可能与
  ruoyi-vue-pro 权限系统保持一致）
- 参考代码：`/data/java/ruoyi-vue-pro/` 的 `AuthController` / `PermissionServiceImpl` /
  `RoleServiceImpl` / `MenuServiceImpl` / `DeptServiceImpl` / `PostServiceImpl` /
  `UserController` / `UserProfileController` / `LoginLogController` 与
  `DataScopeEnum` / `LoginLogTypeEnum` / `LoginResultEnum`

## 本轮补齐的能力（比照 ruoyi 逐项对齐）

| 领域 | 本轮落地 |
| --- | --- |
| 权限判定语义 | 新增 `PermissionService` + `CheckPermission` 中间件（`permission` 别名重定向）：**启用角色 → 菜单派生权限**（禁用角色不参与，比照 `getEnableUserRoleListByUserIdFromCache`），super_admin 全量放行；spatie 原生 can() 不感知角色状态，故路由保护不再走 spatie 中间件（`role:` / `role_or_permission:` 保留） |
| 部门 | `system_depts`（树形 CRUD + 精简列表 + 子孙部门解析），比照 `DeptController` / `DeptServiceImpl`（父级防环、同级重名、有子部门禁删、引用校验存在且启用） |
| 岗位 | `system_posts` + `system_user_posts`（分页 CRUD + 精简列表），用户岗位整体同步；删除岗位解除用户挂载（比 ruoyi 更严格：ruoyi 不清理 `system_user_post`） |
| 数据范围 | `system_roles` 增加 `data_scope`（1全部/2指定部门/3本部门/4本部门及以下/5仅本人）与 `data_scope_dept_ids`；`PUT /roles/{role}/data-scope`（比照 `assign-role-data-scope`）；`PermissionService::userDeptDataPermission` 汇总输出 `{all, dept_ids, self}`（比照 `getDeptDataPermission`）供业务模块按部门过滤 |
| 管理员鉴权 | ① 登录图形验证码（复用 baseTool CaptchaService，`usercenter.auth.captcha_enable` 开关默认开，比照 `yudao.captcha.enable`）；② **双令牌**：登录签发「访问令牌（默认 TTL）+ 刷新令牌（`token_type=refresh_token` 声明 + `usercenter.auth.refresh_ttl`，默认 30 天）」，`POST /auth/refresh` 以刷新令牌换新对（旧刷新令牌一次性拉黑），刷新令牌不得作为访问令牌（EnsureTokenVersionMatches 拒绝）；③ 登录/登出/失败写 `system_login_logs`（比照 `createLoginLog`，result 枚举含验证码/禁用/删除场景码）；④ 登录成功更新 `last_login_ip` / `last_login_at`（比照 `updateUserLogin`） |
| 权限信息聚合 | `GET /auth/permission-info` 一次返回 user + roles + permissions + 菜单树（比照 `get-permission-info`，导航树剔除按钮节点，禁用角色/菜单剔除；super_admin=全部） |
| 个人资料 | `GET/PUT /auth/profile`（比照 `UserProfileController`：昵称/邮箱/手机号/性别/头像，唯一性忽略自身） |
| 精简列表 | `/users/simple`、`/roles/simple`、`/depts/simple`、`/posts/simple`、`/menus/simple`（比照各 `simple-list`，仅启用数据，登录即可访问无独立权限标识） |
| 用户管理增强 | `PUT /users/{user}/status`（比照 `update-status`，权限 `system:user:update`）；用户字段增加 `dept_id` / `post_ids` / `avatar` / `sex` / `remark`；列表按部门过滤**含子部门**（比照 `getDeptCondition`） |
| 角色管理增强 | 内置角色（type=1）一律禁改禁删（原仅 super_admin，比照 `validateRoleForUpdate`）；创建禁用 `super_admin` 标识（比照 `ROLE_ADMIN_CODE_ERROR`）与 display_name 重名校验；创建强制 `type=自定义`、默认 `data_scope=全部`（比照 `createRole`）；**删除角色改为级联清理用户挂载**（比照 `processRoleDeleted`，原「占用即 409」行为废止）；分配角色时校验角色存在且启用（比照 `validateRoleList`） |
| 菜单管理增强 | 按钮节点路由/图标/组件字段归一化置空（比照 `initMenuProperty`） |
| 登录日志查询 | `GET /login-logs`（比照 `LoginLogController` 分页查询，权限 `system:login-log:query`） |

## 表结构变更（新增 6 个迁移，均跑在 mod_user_center）

| 迁移 | 内容 |
| --- | --- |
| `create_system_depts_table` | 部门表（parent_id 树、name/sort/leader_user_id/phone/email/status） |
| `create_system_posts_table` | 岗位表（code/name 唯一、sort/status/remark） |
| `create_system_user_posts_table` | 用户-岗位关联（复合主键） |
| `add_data_scope_to_system_roles_table` | data_scope + data_scope_dept_ids（JSON） |
| `add_admin_fields_to_system_users_table` | dept_id/avatar/sex/remark/last_login_ip/last_login_at |
| `create_system_login_logs_table` | 登录日志（log_type/username/user_ip/user_agent/result/created_at） |

## 权限标识种子（MenuSeeder 增补，幂等）

- 部门管理：`system:dept:query / create / update / delete`（列表与详情共用 query，比照 ruoyi）
- 岗位管理：`system:post:query / create / update / delete`（分页与详情共用 query）
- 角色管理新增按钮「设置数据权限」：`system:permission:assign-role-data-scope`
- 日志管理（目录）→ 登录日志 → `system:login-log:query`
- 种子后菜单 36 节点 / 权限登记 28 项（幂等补种不改动既有行）

## 令牌响应（AuthTokenResource，增量字段不破坏 v1 契约）

新增 ruoyi `AuthLoginRespVO` 对齐字段：`user_id` / `access_token` /
`refresh_token` / `expires_time`；保留既有 `token`（= access_token）、
`token_type` / `expires_in` / `user`。

## 与 ruoyi-vue-pro 的差异（本轮取舍）

| 差异 | 原因 |
| --- | --- |
| 令牌为 JWT 双令牌（非 OAuth2 存储型 token 对） | 模块基础需求固定 jwt-auth；行为面（登录签发对 / refresh-token 端点 / logout 拉黑）与 ruoyi 一致 |
| 无 OAuth2 令牌管理端点（token 分页/删除、客户端管理） | JWT 无落库令牌，黑名单由 invalidate 承担 |
| 禁用用户 / 重置密码即时吊销令牌（token_version + 1） | 沿用本项目 token_version 约定（删除/改密 +1），比 ruoyi「等令牌自然过期」更严格 |
| 登录日志无 trace_id / user_type 列，无社交登录 | 单用户类型、无链路追踪与社交绑定子系统 |
| 数据范围提供解析服务（userDeptDataPermission），未做 SQL 自动改写 | ruoyi 靠 MyBatis 拦截器 + @DataPermission；Laravel 无对应设施，业务模块接入时按 DTO 过滤（业务表尚无 dept_id 落点） |
| 部门/岗位无 Excel 导入导出、无租户列 | 无 Excel 基础设施；排除多租户 |
| 角色删除级联清理挂载（无物理外键风格保持一致） | ruoyi 逻辑删除 + processRoleDeleted 的等价实现 |
| 用户 list/query 权限标识沿用首轮（user 模块与 ruoyi 一致；role/menu 为超集） | 避免破坏既有授权数据；新增 dept/post/login-log 严格按 ruoyi 标识 |

## 验证

- 全量 `php artisan test` → **211 用例 / 848 断言通过**（userCenter 143：认证 30 /
  令牌版本 6 / 用户 31 / 角色 20 / 菜单 15 / 部门 12 / 岗位 13 / 个人资料 6 /
  登录日志 7 / 权限系统 7... 以实际文件计），含每个新端点的成功、验证 422、
  未认证 401、无权限 403 与响应信封断言；
- 关键行为用例：禁用角色不授权（403）、刷新令牌一次性、刷新令牌不能作访问令牌、
  验证码开关、内置角色保护、角色删除级联、禁用角色不可分配、数据范围读写、
  部门过滤含子部门、禁用用户即时吊销令牌、登录日志分类落库；
- 开发库（MySQL online_passport）：`module:migrate UserCenter` 6 个新迁移 Ran、
  `module:seed` 幂等补种（36 菜单 / 28 权限）、tinker 冒烟：superadmin 登录
  （密码按需求重置为 123456）→ 双令牌 claims 正确 → refresh 换新对 →
  `hasAnyPermissions(system:dept:query)=true` → 登录日志/last_login 落库；
- `vendor/bin/pint --dirty` 通过；`php artisan route:list --path=api/v1/user-center`
  → 48 条；
- 接口文档重生成：`php artisan module:api-docs UserCenter`（48 操作，覆盖
  `.requirements/md/modules/user-center/api.json`）。

## 变更文件清单（本轮）

| 文件 | 变更 |
| --- | --- |
| `Modules/UserCenter/app/Enums/{DataScope,Sex,LoginLogType,LoginResult}.php` | 新增枚举 |
| `Modules/UserCenter/app/Models/{Dept,Post,LoginLog}.php` | 新增模型（$connection/$table 显式声明） |
| `Modules/UserCenter/app/Models/{User,Role}.php` | dept/posts 关系、管理员字段、data_scope cast、isBuiltin/isDisabled |
| `Modules/UserCenter/app/Services/{PermissionService,DeptService,PostService,LoginLogService}.php` | 新增服务 |
| `Modules/UserCenter/app/Services/{AuthService,UserService,RoleService,MenuService}.php` | 双令牌/验证码/登录日志、部门岗位/状态、数据范围/内置保护/级联、simpleTree/按钮归一化 |
| `Modules/UserCenter/app/Http/Middleware/{CheckPermission,EnsureTokenVersionMatches}.php` | ruoyi 语义权限判定；刷新令牌/禁用用户拒绝 |
| `Modules/UserCenter/app/Http/Controllers/{AuthController,UserController,RoleController,MenuController}.php` | 扩展端点 |
| `Modules/UserCenter/app/Http/Controllers/{DeptController,PostController,LoginLogController}.php` | 新增控制器 |
| `Modules/UserCenter/app/Http/Requests/…`（11 个新增 + 6 个更新） | 表单校验 |
| `Modules/UserCenter/app/Http/Resources/…`（8 个新增 + 3 个更新） | 负载（含 AuthPermissionInfoResource、各 simple 资源） |
| `Modules/UserCenter/app/Exceptions/{DeptStructureException,PostStructureException,RoleAssignmentException}.php` + 既有扩展 | 409 业务异常 |
| `Modules/UserCenter/database/migrations/2026_12_09_*`（6 个） | 表结构 |
| `Modules/UserCenter/database/factories/{DeptFactory,PostFactory,LoginLogFactory}.php` | 测试工厂 |
| `Modules/UserCenter/database/seeders/MenuSeeder.php` | 部门/岗位/日志菜单 + 数据范围按钮 |
| `Modules/UserCenter/config/config.php` | auth.captcha_enable / auth.refresh_ttl |
| `bootstrap/app.php` | `permission` 别名 → CheckPermission；新异常渲染 |
| `phpunit.xml`、`.env.example` | 验证码关闭 + 刷新 TTL 测试覆盖；env 键说明 |
| `routes/api.php`（模块） | 48 条路由 |
| `tests/Feature/UserCenter/`（4 个新增文件 + 4 个更新） | 功能测试 |
| `.requirements/md/modules/user-center/api.json` | 接口文档重生成 |
