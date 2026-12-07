# 需求1 处理结果：Claude 项目配置体系初始化

> 日期：2026-11-30
> 项目：new-laravel（Laravel 13.17 / PHP 8.4，多模块、多商户、多数据库的后端 API 服务）
> 需求来源：`.requirements/ai/ai.txt` 需求1（其余需求按文件中"本次忽略以下所有需求"的说明未执行）

## 一、任务回顾

目标：结合项目定位（多模块、多商户系统；不同模块使用不同数据库、支持多种数据库类型、默认 MySQL；只提供后端 API），参考给定目录结构，完善 Claude 相关设置，生成 agents、skills、rules、commands、hooks 相关文件，并将处理结果记录到本文件。

## 二、前置工作：Laravel Boost 初始化

按照项目 `CLAUDE.md` 的引导，先完成了 Boost 安装：

```sh
composer require laravel/boost --dev   # 安装 laravel/boost ^2.10
php artisan boost:install              # 写入 Claude Code 相关配置
```

Boost 自动完成了（这些不属于本次手写内容，但属于当前 `.claude/` 的组成部分）：

| 产物 | 说明 |
|---|---|
| `CLAUDE.md` / `AGENTS.md` | 被 Boost 替换为针对本应用生成的协作准则（foundation / boost / php / laravel-core / pint / phpunit 等规则段落） |
| `.claude/skills/`（5 个） | `deploying-to-cloud`、`infer-conventions`、`laravel-best-practices`、`tailwindcss-development`、`testing-best-practices` |
| `.mcp.json` | 注册 `laravel-boost` MCP 服务器（`php artisan boost:mcp`） |
| `boost.json` | Boost 自身配置（agents=claude_code、guidelines/skills/mcp 开启） |

## 三、最终目录结构

```
.claude/
├── settings.json            # 项目基础设置（提交 Git）：权限白/黑名单 + 钩子接线 + 启用项目 MCP
├── settings.local.json      # 本地个人覆盖（已加入 .gitignore，不入库）
├── agents/                  # 自定义子代理（4 个）
│   ├── module-architect.md
│   ├── database-connector.md
│   ├── api-reviewer.md
│   └── test-writer.md
├── skills/                  # 技能（自定义 3 个 + Boost 生成 5 个）
│   ├── create-module/       # SKILL.md + references/module-template.md
│   ├── add-module-database/ # SKILL.md + references/driver-notes.md
│   ├── api-endpoint/        # SKILL.md + references/endpoint-template.md
│   └── (deploying-to-cloud / infer-conventions / laravel-best-practices /
│        tailwindcss-development / testing-best-practices  ← Boost)
├── rules/                   # 规则文件（5 个）
│   ├── multi-module.md
│   ├── multi-database.md
│   ├── multi-tenant.md
│   ├── laravel-api.md
│   └── testing.md
├── commands/                # 自定义斜杠命令（4 个）
│   ├── make-module.md
│   ├── add-database.md
│   ├── make-endpoint.md
│   └── module-doctor.md
└── hooks/                   # 自动化钩子脚本（4 个，PHP 实现）
    ├── module-context.php   # SessionStart
    ├── guard-database.php   # PreToolUse(Bash)
    ├── format-php.php       # PostToolUse(Edit|Write)
    └── check-db-binding.php # PostToolUse(Edit|Write)
```

同时修改了 `.gitignore`：新增 `.claude/settings.local.json`（本地个人配置不入库，官方推荐做法）。

## 四、编码的核心项目约定

所有配置文件围绕同一套约定（写进 rules，被 agents/skills/commands/hooks 引用）：

- **模块结构**：业务能力一律放在 `app/Modules/<Name>/`（StudlyCase 单数命名），内含 `Http/`（Controllers/Api、Requests、Resources）、`Models/`、`Services/`、`database/migrations`、`Providers/<Name>ServiceProvider`、`routes/api.php`；Provider 注册进 `bootstrap/providers.php`，路由挂载在 `api/v1/<kebab>`。PSR-4 已由 `App\` 覆盖，模块无需改 composer.json。
- **多数据库**：核心/共享表走默认连接（项目约定 **MySQL**）；每个模块独享一条命名连接 `mod_<snake>`，配置在 `config/database.php`，专用环境变量 `MOD_<NAME>_DB_*`（DRIVER/HOST/PORT/DATABASE/USERNAME/PASSWORD），驱动支持 mysql（默认）/pgsql/mariadb/sqlite/sqlsrv。模型与迁移必须声明 `protected $connection`；模块迁移用 `php artisan migrate --database=mod_<x> --path=app/Modules/<X>/database/migrations` 显式执行；**禁止跨库外键与跨库 JOIN**，跨模块完整性由 Service 层保证。
- **多商户**：核心库 `merchants` 表为身份源；模块业务表带索引 `merchant_id`（跨库不做物理外键）；商户范围模型用 `BelongsToMerchant` trait + `MerchantScope` 全局作用域；`merchant.resolve` 中间件从 `X-Merchant-Id` 头解析并写入 `MerchantContext`；每个租户接口必须测试"跨商户访问被拒"。
- **纯 API 后端**：控制器薄（FormRequest 校验 → Service → API Resource 返回）；无状态 Sanctum 认证；`api/v1` 前缀做版本化；错误交给框架统一渲染（401/403/404/422）；测试要求覆盖 happy path / 422 / 401 / 跨商户四类用例，测试中模块连接切到内存 sqlite（phpunit 环境变量覆盖，不改 config 默认值）。

## 五、各文件详细说明

### 1. settings.json（项目设置，入库）

- **permissions.allow**：常用开发命令免确认——`php artisan *`、`vendor/bin/pint *`、`vendor/bin/phpunit *`、`composer install/show/validate`、只读 git（status/diff/log/show）。
- **permissions.deny**（优先级高于 allow）：生产性破坏命令一律拒绝——`db:wipe --force`、`migrate:fresh --force`、`migrate:reset --force`、`migrate:rollback --force`；并拒绝读取 `.env.production` / `.env.live` / `.env.backup`（防密钥泄露进上下文）。
- **hooks**：把 4 个钩子接入 SessionStart / PreToolUse / PostToolUse 事件（见第 7 节矩阵）。
- **enableAllProjectMcpServers: true**：自动启用 `.mcp.json` 里的 laravel-boost MCP，无需每次确认。

### 2. settings.local.json（本地覆盖，不入库）

个人本地开发常用工具白名单示例：`mysql`/`mysqldump`/`mysqladmin`/`psql`/`pg_dump`（用于直连各模块库排查）。每位开发者可自行扩展；已在 `.gitignore` 忽略。

### 3. rules/（规则，Claude 编码时自动遵守）

| 文件 | 作用域(globs) | 内容 |
|---|---|---|
| `multi-module.md` | 全部 | 模块目录结构、Provider 注册方式、模块边界（跨模块只能走对方 Service） |
| `multi-database.md` | 全部 | 连接命名 `mod_*`、env 变量矩阵、模型/迁移 `$connection` 强制、跨库禁外键/JOIN、检查命令 |
| `multi-tenant.md` | `app/Modules/**`、`app/Support/**`、`database/migrations/**`、`tests/**` | 商户数据模型、BelongsToMerchant/MerchantScope、`merchant.resolve` 中间件、防跨租户泄露、测试要求 |
| `laravel-api.md` | `app/Modules/*/Http/**`、`**/routes/**` | API-only 约定：路由版本化、薄控制器、FormRequest、Resource、错误语义、Sanctum 无状态 |
| `testing.md` | `tests/**`、`database/factories/**`、模块 database | RefreshDatabase、多库 sqlite 内存测试接线、工厂 `forMerchant` state、四类必测用例 |

### 4. agents/（子代理，可被主会话委派）

| 代理 | 职责 | 工具 |
|---|---|---|
| `module-architect` | 脚手架新模块（目录、Provider、路由、模型、连接），并验证 route:list / config / pint | 读+写+执行 |
| `database-connector` | 新增/调整 `mod_*` 连接（config/database.php + .env.example），驱动差异化键位，只验证不破坏 | 读+写+执行 |
| `api-reviewer` | 只读审计 API 层：按 rules 检查租户隔离、数据库绑定、分层、契约，输出分级 findings（文件:行号） | 只读 |
| `test-writer` | 为端点写特性测试（happy/422/401/跨商户），跑绿为止 | 读+写+执行 |

### 5. skills/（技能，按需触发）

自定义 3 个（均含代码模板 references）：

- **create-module**：新建模块的完整步骤与产物校验；模板文件含 ServiceProvider、routes/api.php、基模型、首个迁移、providers.php 注册、config 连接片段。
- **add-module-database**：连接配置流程 + `references/driver-notes.md`（pgsql search_path、sqlite `:memory:` 测试、mariadb/sqlsrv 差异、env 变量命名矩阵）。
- **api-endpoint**：单资源端点端到端流程（路由→FormRequest→薄控制器→Service→Resource→工厂→测试→reviewer 审计）；`references/endpoint-template.md` 提供全套 PHP 代码模板。

（Boost 提供的 5 个技能见第二节，与自定义技能互不冲突。）

### 6. commands/（斜杠命令，`/project:*` 调用）

| 命令 | 用法 | 效果 |
|---|---|---|
| `/project:make-module <Name> [driver]` | `/project:make-module Order` | 委派 module-architect 脚手架模块并验证 |
| `/project:add-database <Module> <driver>` | `/project:add-database Order pgsql` | 委派 database-connector 配置连接并验证 |
| `/project:make-endpoint <Module> <Resource> [actions]` | `/project:make-endpoint Order Product` | 走 api-endpoint 技能全流程 + test-writer + api-reviewer |
| `/project:module-doctor [Module]` | `/project:module-doctor` | 只读体检：Provider 注册/连接/路由/迁移状态/租户安全/lint，输出分级报告 |

### 7. hooks/（钩子，settings.json 接线后自动执行）

| 脚本 | 事件 | 行为 |
|---|---|---|
| `module-context.php` | SessionStart | 向会话注入项目简报：项目定位、规则/技能索引、默认连接、模块与 `mod_*` 连接映射（当前会显示"尚无模块"及建议命令）。只输出连接名，不碰凭据 |
| `guard-database.php` | PreToolUse(Bash) | 拦截 `db:wipe` / `migrate:fresh` / `migrate:reset` / `migrate:rollback` / `schema:dump`：仅当 `.env` 的 `APP_ENV` ∈ {local, testing, dev, development} 放行，否则 exit 2 阻断并给出说明（多库系统一个命令伤所有模块的数据） |
| `format-php.php` | PostToolUse(Edit\|Write) | Claude 每次写/改项目内 `.php` 文件（vendor 除外）后自动跑 `vendor/bin/pint` 格式化；非阻塞 |
| `check-db-binding.php` | PostToolUse(Edit\|Write) | 新写的模块迁移/模型若未声明 `$connection`，立即以 exit 2 提醒 Claude 补上 `protected $connection = 'mod_<x>'` |

选择 PHP 实现钩子的原因：环境无 `jq`，而 PHP 8.4 是本项目必有运行时，JSON 解析与字符串处理最稳。

## 六、验证结果

- `settings.json` / `settings.local.json`：`json_decode` 校验合法；写入后自定义技能与命令立即出现在本会话的可用技能/命令列表中（Claude Code 已识别）。
- 4 个钩子脚本：`php -l` 无语法错误；并以模拟 stdin JSON 实测——
  - guard-database：local 放行（exit 0）；APP_ENV=production 时 `migrate:fresh --force`、`db:wipe`、`migrate:rollback` 均被阻断（exit 2 且给出原因）；非数据库命令不受影响；空输入安全退出。
  - check-db-binding：无 `$connection` 的模块迁移/模型分别警告并正确推导连接名（`mod_order`、`mod_inventory`）；已声明则静默；根目录文件不受影响。
  - format-php：项目内坏风格 PHP 文件被 Pint 自动格式化；项目外与 vendor 路径跳过。
  - module-context：正确输出项目简报（当前无模块时给出 `/project:make-module` 建议）。
- 整个测试套件（`php artisan test`）未受影响，项目本体零改动（仅新增配置文件与 .gitignore 一行）。

## 七、典型工作流示例

```text
1. 新建模块：      /project:make-module Order            （脚手架 + mysql 连接占位）
2. 换数据库引擎：  /project:add-database Order pgsql     （改配置 + env + 验证）
3. 加业务接口：    /project:make-endpoint Order Product  （模型/路由/请求/资源/工厂/测试/审计）
4. 日常体检：      /project:module-doctor                （连接、路由、迁移、租户安全）
```

模块数据库迁移（须显式指定连接与路径）：

```sh
php artisan migrate --database=mod_order --path=app/Modules/Order/database/migrations
```

## 八、维护建议

- 模块约定如有演进（如引入模块注册器 `config/modules.php`），同步更新 `.claude/rules/multi-*.md`，agents/skills/commands 均引用规则，改一处即可全局生效。
- 生产部署前可在用户级或企业级设置中进一步收紧（例如禁读 `.env`、禁 `Bash(php artisan tinker *)`）。
- Boost 升级（`composer update laravel/boost` 后重跑 `boost:install`）会重写 `CLAUDE.md` 指引段落，不影响本目录的自定义内容；`boost.json` 记录其自身安装项。
- 建议把 `.claude/`（除 `settings.local.json`）随仓库提交，团队成员共享同一套规范。

## 九、未执行的需求（按需求文件声明"本次忽略"）

需求文件中"本次忽略以下所有需求"之后的内容——`intro-CLAUDE.md`、`intro-settings.md`、`intro-agents.md`、`intro-commands.md`、`intro-hooks.md`、`intro-rules.md`、`intro-skills.md` 各分析文档，以及需求3（MCP 配置 `mcp.md`）、需求2（Boost 分析 `intro-boost.md`）——本次均未处理，需要时另行安排。
