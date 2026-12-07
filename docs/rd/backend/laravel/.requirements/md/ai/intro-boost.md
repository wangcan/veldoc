# 需求2 分析：laravel/boost 模块与 AI 编程中的生效机制

> 日期：2026-11-30
> 需求来源：`.requirements/ai/ai.txt` 需求2（第一项）
> 本文基于对 `vendor/laravel/boost`（v2.10）源码的实际分析 + 本会话中 `boost:install` 的真实执行记录

## 一、Boost 是什么

`laravel/boost` 是 Laravel 官方推出的 **AI 编程加速器**（composer dev 依赖，MIT 协议）。它的定位一句话概括：**把"AI 助手写好 Laravel 代码所需的上下文与工具"标准化地注入到开发环境**——让 AI 生成的代码符合 Laravel 生态的版本、惯例与最佳实践，而不是靠模型记忆去猜。

本项目中以 dev 依赖安装（`composer.json` → `require-dev: "laravel/boost": "^2.10"`），运行时依赖 `laravel/mcp`（MCP 服务器框架）、`laravel/prompts`（交互式安装向导）、`laravel/roster`、`guzzlehttp/guzzle`。

## 二、在本项目中的安装与集成情况

安装命令（已执行）：

```sh
composer require laravel/boost --dev
php artisan boost:install
```

`boost:install` 的实际行为（本会话实测输出）：

| 步骤 | 实际产物（写入项目根目录） |
|---|---|
| 检测本机已装的 AI 编码代理 | 识别到 **Claude Code**（`Install/Agents/` 支持 ClaudeCode、Codex、Cursor、Copilot、Amp、Zed、Junie、Kiro、OpenCode、GrokBuild、Pi、Antigravity 等十余种，`AgentsDetector` 自动探测，互不干扰） |
| 生成准则（Guidelines） | 重写 `CLAUDE.md` 与 `AGENTS.md`：用 `.ai/*.blade.php` 模板按已装包渲染出 7 段规则（foundation / boost / php / laravel-core / pint-core / phpunit-core / deployments） |
| 同步技能（Skills） | 向 `.claude/skills/` 同步 5 个技能：`infer-conventions`、`laravel-best-practices`、`testing-best-practices`、`deploying-to-cloud`、`tailwindcss-development` |
| 注册 MCP 服务器 | 生成/更新 `.mcp.json`：`php artisan boost:mcp`（stdio 方式启动） |
| 记录安装状态 | `boost.json`：`{"agents":["claude_code"],"cloud":true,"guidelines":true,"mcp":true,"skills":[...5个技能名]}` |

## 三、包结构解析（vendor/laravel/boost）

```
laravel/boost/
├── .ai/                        # 准则与技能的 Blade 模板库（按领域分组）
│   ├── foundation/boost/php/laravel/pint/phpunit/deployments/*.blade.php   # → 渲染进 CLAUDE.md
│   ├── laravel/skill/laravel-best-practices/{SKILL.md, rules/*.md}          # → 同步为 .claude/skills
│   ├── tailwindcss/{3,4}/、livewire/4/、inertia-*、pest/、sail/、volt/...   # 按项目实际安装的包选择渲染
│   └── enforce-tests.blade.php                                              # 测试强制规则
├── config/boost.php            # 可发布配置（开关、排除项、可执行路径）
├── src/
│   ├── BoostServiceProvider    # 注册命令、路由（/_boost/browser-logs）
│   ├── Console/                # boost:install / boost:update / boost:mcp / boost:add-skill /
│   │                           # boost:list-skills / boost:index-rules / boost:execute-tool
│   ├── Install/                # 安装器：Agents/*（各 AI 工具适配器）、GuidelineComposer/Writer、
│   │                           # SkillComposer/Writer、McpWriter（.mcp.json / TOML 双格式）
│   ├── Mcp/                    # MCP 服务器实现：ToolRegistry（工具注册）、Tools/*（各工具）、
│   │                           # Resources/ApplicationInfo、Prompts/*（升级类提示词）
│   ├── Middleware/InjectBoost  # 向 HTML 响应注入浏览器日志收集脚本
│   ├── Rules/                  # .ai/rules 规则仓库（frontmatter 解析、索引）
│   ├── Skills/Remote/          # 从 GitHub 远程安装技能 + 安全审计（SkillAuditor/Risk）
│   └── Support/                # Composer/Npm/包注册表等辅助
```

`boost:mcp` 的实现（`Console/StartCommand.php`）只是代理到 `Artisan::call('mcp:start laravel-boost')`——真正 MCP 框架由 `laravel/mcp` 提供。

## 四、Boost 提供的 Artisan 命令

`php artisan list` 实测输出：

| 命令 | 作用 |
|---|---|
| `boost:install` | 安装/刷新：准则 + 技能 + MCP 配置（交互式选择目标 AI 工具） |
| `boost:update` | 升级准则与技能到最新指引（升级包后重跑即可，会重写 CLAUDE.md 的指引段落） |
| `boost:mcp` | 启动 MCP 服务器（由 `.mcp.json` 调起，平时无需手动执行） |
| `boost:add-skill` | 从远程 GitHub 仓库添加第三方技能（带 `SkillAuditor` 安全审计） |
| `boost:list-skills` | 列出项目当前所有技能 |
| `boost:index-rules` | 从 `.ai/rules/` 规则文件重建索引（index.md） |
| `boost:execute-tool` | 命令行直接调用某个 MCP 工具（调试用） |

## 五、Boost MCP 服务器（实测工具清单）

本会话对 `php artisan boost:mcp` 做了 JSON-RPC 握手与 `tools/list` 实测，服务器正常应答（`serverInfo: Laravel Boost`），实际暴露 9 个工具：

| 工具 | 作用 |
|---|---|
| `search-docs` | **核心工具**。检索与本项目已安装包版本匹配的最新官方文档（Laravel 13、Inertia、Pest、Livewire、Filament、Tailwind 等），支持多查询、按包过滤、token 上限。CLAUDE.md 明确要求"改 Laravel 生态 API 前先用它" |
| `database-connections` | 列出应用配置的全部数据库连接名（**多模块多库场景可直接看到所有 `mod_*` 连接**） |
| `database-query` | 对配置的数据库执行**只读** SQL（替代在 tinker 里写裸 SQL） |
| `database-schema` | 读取表结构（表、列、索引），写迁移/模型前先查（支持 MySQL/PostgreSQL/SQLite 驱动） |
| `browser-logs` | 读取浏览器端日志（配合 InjectBoost 中间件注入的前端采集脚本） |
| `last-error` | 应用最近一次异常详情（含行号、堆栈） |
| `read-log-entries` | 读取 `storage/logs/laravel.log` 最近 N 条（正确处理多行 PSR-3 记录） |
| `get-absolute-url` | 解析相对路径/命名路由的绝对 URL（分享链接前必用） |
| `record-rule` | 把"决策/陷阱/长期约束"写成 `.ai/rules/` 下的 Markdown 规则（沉淀项目知识） |

另有 Resources（`ApplicationInfo` 应用信息）与 Prompts（`upgrade-laravel-v13`、`laravel-code-simplifier` 等 AI 提示词模板）。

## 六、AI 编程时 Boost 如何生效（三层机制）

Boost 的生效不靠运行时侵入业务代码，而是**改造 AI 助手的工作环境**，分三层：

```
┌─ 第1层 指令层（静态、每次会话必然生效） ─────────────────────────────┐
│ CLAUDE.md / AGENTS.md 由 Boost 渲染生成 → Claude Code 每次会话自动加载 │
│ 内容随项目实际依赖变化：本项目渲染了 7 段（PHP 8.4 版本匹配、search-docs│
│ 优先、artisan/tinker/pint 用法、模型工厂与测试规范、Laravel 惯例等）    │
└──────────────────────────────────────────────────────────────────────┘
┌─ 第2层 技能层（按需触发） ────────────────────────────────────────────┐
│ .claude/skills/ 同步 5 个技能，每个 SKILL.md 描述了触发时机             │
│ → 写测试时激活 testing-best-practices；写控制器时激活                  │
│   laravel-best-practices（含 17 个细分规则文件按需加载，节省上下文）    │
└──────────────────────────────────────────────────────────────────────┘
┌─ 第3层 工具层（运行时、真实数据） ─────────────────────────────────────┐
│ .mcp.json 注册 boost:mcp → AI 可直接调用 9 个 MCP 工具查询"真实"状态：  │
│ 查文档（版本匹配）、查库（连接/表结构/只读查询）、查日志/异常、记规则     │
└──────────────────────────────────────────────────────────────────────┘
```

补充两条链路：

- **浏览器日志链路**（对本项目价值有限）：`InjectBoost` 中间件向 HTML 响应注入采集脚本 → `POST /_boost/browser-logs` → 存入 `browser` 日志通道 → `browser-logs` 工具读取。本项目是**纯 API 后端**，响应多为 JSON（中间件会跳过非 HTML 响应），此链路基本不适用，前端侧调试时才有意义。
- **规则沉淀链路**：AI 用 `record-rule` 工具把踩过的坑写成 `.ai/rules/*.md`（带 frontmatter 路径匹配）→ `boost:index-rules` 重建 `index.md` → CLAUDE.md 的 boost 规则段要求 Claude **写代码前必须先查 index 并读匹配的规则文件**。这与本项目自建的 `.claude/rules/`（Claude Code 原生规则目录）互补：`.ai/rules` 偏"踩坑记录、动态沉淀"，`.claude/rules` 偏"架构约定、人工维护"。

## 七、配置项与开关

- `boost.json`（项目根）：记录安装选择——装给了哪些 agent、启用了哪些能力（guidelines/skills/mcp/cloud）。
- `config/boost.php`（可 `vendor:publish --tag=boost-config` 发布后自定义）：
  - `BOOST_ENABLED`：总开关（false 时路由与浏览器日志功能全部停用，MCP 工具同样失效）；
  - `rules.enabled` / `rules.scoped_guidelines`：`.ai/rules` 规则系统及路径作用域准则的开关；
  - `guidelines.exclude` / `skills.exclude`：排除不需要的准则/技能（如 tailwindcss）；
  - `executable_paths`：php/composer/npm 自定义路径。
- 与 Claude Code 的联动：上轮配置的 `.claude/settings.json` 中 `enableAllProjectMcpServers: true` 使项目级 `.mcp.json` 中的 Boost MCP **免确认自动启用**。

## 八、对本项目的价值与建议

结合"多模块、多商户、多数据库、API-only"的项目定位，Boost 的价值点：

1. **版本对齐**：准则明确"以 composer 实际版本为准"（Laravel 13.17 / PHPUnit 12 / Pint 1.27），避免 AI 写出旧版 API；`search-docs` 返回的就是匹配当前版本的文档。
2. **多数据库天然兼容**：`database-connections` / `database-query` / `database-schema` 走的是 Laravel 连接配置——本项目每个模块的 `mod_*` 连接都能被查询（`database-query` 指定连接即可），跨模块排查表结构非常方便。
3. **纯 API 场景**：`last-error` + `read-log-entries` 对 API 调试实用（前端注入链路用不上）。
4. **知识沉淀**：多模块/多库的踩坑（如"某驱动不支持某语法"）用 `record-rule` 固化到 `.ai/rules`，团队与 AI 共享。

维护建议：升级 Boost（`composer update laravel/boost`）后跑一次 `boost:install`（或 `boost:update`）刷新准则与技能；它会重写 CLAUDE.md 的指引段落，但不影响 `.claude/` 下自建的 agents/rules/commands/hooks（`.mcp.json` 中的自建服务器条目也需留意合并）。

## 九、验证记录（本文结论的依据）

- `boost:install` 全过程输出（7 段准则、5 个技能、MCP 注册、Claude Code 适配 ✓）；
- `php artisan list | grep boost`：6 个命令与文档一致；
- `php artisan boost:mcp` JSON-RPC 握手：`initialize` 应答正常（protocolVersion 2025-11-25），`tools/list` 返回上表 9 个工具；
- 包源码逐目录核对（`.ai/` 模板、`Install/Agents/` 15 个代理适配器、`Mcp/Tools/` 源文件、`StartCommand` 代理 `mcp:start`）。
