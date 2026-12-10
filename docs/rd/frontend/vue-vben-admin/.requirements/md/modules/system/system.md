# 系统基础通用模块（前端）— 需求实施记录

- 需求来源：`.requirements/modules/system/task.txt`
- 实施日期：2026-12-08（延续 2026-12-07 会话的未完成产出，本次补齐并修复）
- 实施应用：`apps/web-antd`（Ant Design Vue）
- 后端对接：研发环境 `http://49.235.53.53:9001`，接口前缀 `/api/v1`（vite dev proxy 转发）
- 接口规范：user-center / base-tool 两份 OpenAPI JSON（veldoc：`http://49.235.53.53:8011`）

## 需求回顾

1. 管理员登录认证、授权、角色；
2. 用户管理、用户角色、角色权限、菜单管理维护；
3. 短信平台、短信模版管理（后端规范中即短信平台 + 发送记录 + 验证码）；
4. 登录认证、权限分配、菜单渲染、动态路由、刷新 token、退出登录；
5. 后台用户/菜单/角色管理维护；短信平台/短信发送记录管理维护。

「本次忽略以下所有需求描述」之后无内容，无忽略项。

## 架构决策

| 决策 | 说明 |
| --- | --- |
| `app.accessMode: 'backend'` | 菜单/动态路由全部来自后端 `GET /user-center/auth/menus`（信封解包 → ruoyi 树 → vben `RouteRecordStringComponent` 转换，按钮与禁用节点跳过），前端不写业务静态路由模块 |
| `app.defaultHomePath: '/system/user'` | 后端无独立首页菜单，登录后进用户管理 |
| `app.enableRefreshToken: true` | 401 时自动 `POST /auth/refresh` 轮换令牌并重试原请求（队列去重，失败回登录） |
| 响应信封适配 | `{ data, message, http_code, status }`，`defaultResponseInterceptor(codeField: status, dataField: data, successCode: 0)`；业务错误（HTTP 200 + status=1）抛错提示；401 走令牌刷新 |
| Laravel 分页归一化 | 信封内分页接口的 data 为 `{ data: [...], links, meta }` 分页器结构，在 requestClient 响应拦截器统一转为 `{ items, total }`（与 vxe-table 适配层约定一致）——已实测研发环境确认该结构 |
| 权限码 | `getAccessCodesApi` 取 `/auth/me` 的 `permissions`；`super_admin` 后端不返回权限列表，前端以通配符 `*` 表示全量（`src/utils/permission.ts` 的 hasAnyCode/hasAllCodes） |
| baseURL | `VITE_GLOB_API_URL=/api/v1`（dev 经 proxy → `http://49.235.53.53:9001`，prod 由网关反代 `/api`）；`VITE_NITRO_MOCK=false` |

## 完成项

### 1. 认证与会话（`src/api/core/auth.ts`、`src/store/auth.ts`、`src/api/request.ts`）

- 登录（账密 `POST /auth/login`）、手机验证码登录（`POST /auth/mobile-login`，验证码发送走 baseTool `scene=login`，登录页 `code-login.vue` 已接 6 位验证码 + 倒计时）；
- 刷新令牌（`POST /auth/refresh`，携带当前 Bearer，旧令牌进黑名单；`baseRequestClient` 不解信封手动取 `data`）、退出登录（`POST /auth/logout`，令牌拉黑，回登录页带 redirect）；
- 当前用户 `GET /auth/me` → `mapProfileToUserInfo`（保留 mobile/email/nickname 等原始字段供个人页使用）+ 权限码同步；
- 当前用户修改密码 `PUT /auth/password`（`views/_core/profile/password-setting.vue`，成功后更新本地令牌为新 token_version 令牌）；`base-setting.vue` 回显后端用户信息；
- 登录成功通知、会话过期（modal 模式弹窗 / page 模式登出）等沿用框架行为。

### 2. 菜单渲染与动态路由（`src/api/core/menu.ts`、`src/router/access.ts`）

- `GET /auth/menus` 树 → vben 路由结构：根级 component `BasicLayout`；目录/菜单生成路由（组件路径如 `system/user/index` 由框架 `pageMap`（`import.meta.glob('../views/**/*.vue')`）解析）；按钮(3)与禁用节点跳过；`component_name` 缺省时由 path 生成 PascalCase name（keepAlive 依赖）。

### 3. 用户管理（`src/views/system/user/`、`src/api/system/user.ts`）

- 分页列表（name/mobile/status 筛选）、新建（含初始密码 + 角色分配）、更新、标记删除、管理员重置密码（`PUT /users/{id}/password`）、角色整体同步（`PUT /users/{id}/roles`）；
- 按钮按 `system:user:create/update/delete/update-password`、`system:permission:assign-user-role` 权限码控制显隐。

### 4. 角色管理（`src/views/system/role/`、`src/api/system/role.ts`）

- 分页列表、新建/更新（可同时授予菜单）、删除（super_admin 与在用角色后端拒绝）、角色菜单授权（树勾选，勾选 + 半选一并提交保证父子链路完整，`PUT /roles/{id}/menus` 整体替换）、已授权菜单 id 回显（`GET /roles/{id}/menus`）；
- 权限码：`system:role:*`、`system:permission:assign-role-menu`。

### 5. 菜单管理（`src/views/system/menu/`、`src/api/system/menu.ts`）

- 全量菜单树表格（treeConfig 展示，name/status/type 筛选）、新建/更新（父级下拉排除自身子树防环、按钮类型必填权限标识、目录/菜单必填路由地址的联动校验）、删除（有子节点后端拒绝）；
- 权限码：`system:menu:*`。

### 6. 短信平台与发送记录（`src/views/base-tool/`、`src/api/base-tool/sms.ts`）

- 平台分页列表（code/status 筛选）、新建、更新（整体替换语义：回显完整详情，凭据脱敏 `******`，更新需重新填写完整凭据，表单按 aliyun/tencent 驱动动态切换凭据字段 + 四场景模板编码）、删除；
- 发送记录只读分页列表（mobile/scene/platform_id/status 筛选）+ 详情弹窗；
- baseTool 短信端点未挂权限标识（OpenAPI 无 security 声明），按钮不做权限码控制。

### 7. 基础设施

- `src/api/types.ts`：跨模块 `EnabledStatus` / `PageParams` / `PageResult`；
- 国际化：`src/locales/langs/{zh-CN,en-US}/{system,base-tool}.json`，键完全对齐（80+37 键）；
- 质量门禁：`pnpm lint`、`pnpm check:type` 全部通过。

## 本次会话修复的问题（上次会话遗留）

1. **Laravel 分页归一化拦截器缺失**（运行时缺陷）：视图按 `{items, total}` 消费列表数据，但信封解包后实际是 `{data, links, meta}` 分页器结构，全部列表页会渲染失败。已在 `request.ts` 补拦截器（实测研发环境 `GET /base-tool/sms/platforms` 确认响应结构后修复）。
2. **类型错误 20 处**：`refreshTokenApi` 的 axios 响应/信封类型错位（应用不直接依赖 axios，改结构类型）；`mapProfileToUserInfo` 缺 `desc/token`、`homePath` 非法 undefined；`core/menu.ts` 误导入不存在的 `MenuItem`（应为 `MenuApi.MenuItem`）；4 个表单组件把 `ComputedRef` 直接传给 `schema`（改为打开弹窗时 `formApi.setState({ schema })` 整体替换）；5 个列表页把 `formOptions` 塞进 native grid props（移到 `useVbenVxeGrid({ formOptions, gridOptions })` 调用层，native 选项改用 `VxeTableGridOptions` 类型；`submitOnReset` 在 v5.7 已移除，重置即重查由框架内置）；`menu-assign.vue` 递归函数缺返回类型注解、antd Tree onCheck 签名不匹配（改 `TreeProps['onCheck']`）；`reset-password.vue` undefined 赋值。
3. **eslint 10 处**：import 排序（perfectionist）、`replace` → `replaceAll`、union 类型排序、否定条件（均以 `pnpm format` + 手工修复）。

## 遗留事项（需人工/后端配合）

1. **base-tool 菜单数据未播种**：后端 MenuSeeder 仅覆盖「系统管理 → 用户/角色/菜单管理」。短信平台/发送记录页面需先在「菜单管理」中录入菜单后才会出现在导航（组件路径 `base-tool/sms-platform/index`、`base-tool/sms-record/index`，目录 path 建议 `base-tool`）。可通过菜单管理页面操作，或由后端补 seeder。
2. **研发环境种子密码已变更**：文档记载的 `superadmin/123456` 登录 401，登录链路未能联调实测（接口 ping 正常、短信平台开放端点已实测）。请用有效账号验证登录/菜单渲染。
3. **baseTool 短信管理端点未鉴权**（后端侧）：平台 CRUD 与发送记录无权限校验（仅验证码端点涉及频控），建议后端补 `auth:api` + 权限标识。
4. 图形验证码（captchas）、二维码（qr-codes）接口规范已有但不在本需求范围，未做页面。

## 变更文件清单

| 目录/文件 | 内容 |
| --- | --- |
| `apps/web-antd/.env.development` / `.env.production` | `VITE_GLOB_API_URL=/api/v1`、关闭 Nitro mock |
| `apps/web-antd/vite.config.ts` | `/api` proxy → 研发环境 `http://49.235.53.53:9001` |
| `apps/web-antd/src/preferences.ts` | accessMode backend、defaultHomePath、enableRefreshToken |
| `apps/web-antd/src/api/request.ts` | 信封拦截器 + Laravel 分页归一化 + 令牌刷新接线 + baseRequestClient |
| `apps/web-antd/src/api/core/auth.ts` | 登录/刷新/登出/me/改密 + 权限码 + UserInfo 映射（删除原 user.ts mock） |
| `apps/web-antd/src/api/core/menu.ts` | 后端菜单树 → vben 动态路由转换 |
| `apps/web-antd/src/api/system/{user,role,menu}.ts` | 用户/角色/菜单 API（与 OpenAPI 规范逐一对应） |
| `apps/web-antd/src/api/base-tool/sms.ts` | 短信平台/发送记录/验证码 API |
| `apps/web-antd/src/api/types.ts` | EnabledStatus / PageParams / PageResult |
| `apps/web-antd/src/store/auth.ts` | 账密 + 手机验证码登录、会话装配、登出 |
| `apps/web-antd/src/utils/permission.ts` | hasAnyCode / hasAllCodes（super_admin 通配符） |
| `apps/web-antd/src/views/system/{user,role,menu}/` | 列表页 + 表单/授权/重置密码组件 + data.ts |
| `apps/web-antd/src/views/base-tool/{sms-platform,sms-record}/` | 列表页 + 平台表单/记录详情组件 + data.ts |
| `apps/web-antd/src/views/_core/authentication/{login,code-login}.vue` | name+密码登录、手机验证码登录 |
| `apps/web-antd/src/views/_core/profile/{base-setting,password-setting}.vue` | 后端用户信息回显、改密后更新令牌 |
| `apps/web-antd/src/locales/langs/{zh-CN,en-US}/{system,base-tool}.json` | 双语文案 |

## 验证

- `pnpm lint`（oxfmt + oxlint + eslint + stylelint）通过；
- `pnpm check:type`（vue-tsc）通过；
- 研发环境实测：`GET /base-tool/sms/platforms`（开放端点）信封/分页结构确认、`/user-center/ping` 健康检查正常；
- 登录态接口因种子密码变更未能实测（见遗留事项 2）。
