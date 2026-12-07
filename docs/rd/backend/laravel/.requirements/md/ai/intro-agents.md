# 需求3 分析：.claude/agents/ 目录

> 日期：2026-12-03
> 需求来源：`.requirements/info/ai.txt` 需求3（第三项）
> 本文基于 2026-12-03 配置重构（nwidart 化、去商户）后的现状撰写。

## 一、目录定位与生效机制

`.claude/agents/` 存放**自定义子代理**定义，每个 `.md` 文件一个代理。frontmatter 三要素：

- `name`：代理标识（调度用）；
- `description`：**触发依据**——Claude 判断当前任务匹配描述时通过 Agent 工具启动它，斜杠命令也会点名委托；
- `tools`：该代理被授权使用的工具白名单（如 api-reviewer 没有 Edit/Write，物理上保证只读）。

子代理在**独立上下文**中运行（不共享主会话历史），完成后向主会话返回报告摘要。因此每个代理的提示词都要求"先读 `.claude/rules/` 再动手"——规则文件是跨上下文的共享事实源，这是本套设计的关键：代理不靠记忆，靠每次重读规则。

4 个代理构成一条"模块流水线"：**module-architect（造）→ test-writer（测）→ api-reviewer（审）**，database-connector 横向支撑数据库接线。

## 二、各文件详解

### 1. module-architect.md —— 模块脚手架师

- **工具**：Read, Grep, Glob, Bash, Edit, Write（可写文件）。
- **职责**：创建新业务模块。工作流：命名规范化（StudlyCase 单数）→ `php artisan module:make <Name> --api --no-interaction` **确定性生成**（自动注册、自动 dump-autoload，明确禁止碰 `bootstrap/providers.php`）→ 规范化生成物（`routes/api.php` 改 `auth:sanctum` + `prefix('v1/<kebab>')`、删除多余的 `routes/web.php`）→ 按 multi-database 规则接 `mod_<snake>` 连接（未定库则留 env 占位）→ 扩展类用 `module:make-model` 等生成器 → 验证（`module:list` / `route:list --path=api/v1/<kebab>` / `config:show` / Pint）。
- **硬规则**：不改根 composer.json autoload（merge-plugin 负责）；模块代码不出 `Modules/<Name>/`；无跨库外键/JOIN；业务字段先问用户。
- **调用方**：`/project:make-module` 命令委托它执行。

### 2. api-reviewer.md —— 只读 API 审计员

- **工具**：Read, Grep, Glob, Bash（**无 Edit/Write**，物理只读）。
- **职责**：对照规则文件逐项审计 API 层代码（路由/控制器/请求/资源/服务/模型），输出 `file:line — 问题 → 一行修复` 格式的分级发现清单。三层检查清单：
  - **架构**：业务代码在 `Modules/<Name>/`；控制器薄（无 Eloquent）；经 `module.json` 注册（绝不在 `bootstrap/providers.php`）；模块内无前端噪音（package.json/vite/resources/web.php）；
  - **数据库（最高严重级）**：模型/迁移都声明 `$connection`；无跨库 JOIN/外键；模块工厂有 `newFactory()`；
  - **API 契约**：FormRequest 校验、Resource 输出、状态码语义（不重复实现 NormalizeApiResponse 已做的收敛）、测试三用例覆盖、token/密钥不外泄。
- 明确要求"全部通过就直说，不许编造发现"——防 AI 幻觉式审计。
- **调用方**：`/project:make-endpoint` 收尾时委托审计。

### 3. test-writer.md —— 测试工程师

- **工具**：Read, Grep, Glob, Bash, Edit, Write。
- **职责**：为模块端点写特性测试。工作流：先读被测端点全链路 + 模仿既有测试风格 → `make:test <Name>/... --feature` → 必覆盖三用例（happy / 422 校验 / 401 未认证）→ **按 `http_code`/`status` 信封断言**（NormalizeApiResponse 会把 HTTP 码收敛到 200/401/403/404/500）→ 多库测试接线（内存 sqlite、setUp 里跑模块迁移 `--path=Modules/<Name>/database/migrations --realpath`）→ 跑绿为止。
- **硬规则**：不许弱化断言换绿、不许删测试、保持确定性（无 sleep、工厂造数不 db:seed）。
- **调用方**：`/project:make-endpoint` 委托写测试。

### 4. database-connector.md —— 数据库接线员

- **工具**：Read, Grep, Glob, Bash, Edit, Write。
- **职责**：新增/修复模块数据库连接。工作流：定位目标连接 `mod_<snake>` → 确认驱动（默认 mysql）→ 从 `config/database.php` 对应驱动**原生块复制完整键集**（不发明键）→ 专用 env 变量 `MOD_<NAME>_DB_*` → `.env.example` 加安全默认值（真实凭据只在用户提供时写入 `.env`，绝不回显密码）→ 验证（`config:clear` / `config:show` / 有凭据时 `db:show` 只读）→ 提醒模块迁移命令 `php artisan module:migrate <Name> --database=mod_<snake>`。
- **硬规则**：不动默认/核心连接块；不提交真实凭据；只跑模块连接上的迁移，不跑破坏性命令。
- **调用方**：`/project:add-database` 命令委托它执行。

## 三、协作拓扑（当前流水线）

```
/project:make-module ──> module-architect ──(生成模块 + 接线，必要时用 database-connector 约定)
/project:make-endpoint ──> api-endpoint 技能 ──> test-writer（测试）
                                      └────> api-reviewer（终审）
/project:add-database ──> database-connector
/project:module-doctor ──> 主会话直接执行（只读体检，不委托）
```

## 四、与旧版（多商户方案）的差异

四个代理均已去除商户相关内容（api-reviewer 删除了"租户隔离"整块检查、test-writer 删除跨商户用例与 `forMerchant`、module-architect 改用 `module:make` 确定性脚手架替代手工骨架、database-connector 的迁移命令改为 `module:migrate` 形式）。
