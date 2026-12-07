# 需求3 分析：.claude/hooks/ 目录

> 日期：2026-12-03
> 需求来源：`.requirements/info/ai.txt` 需求3（第五项）
> 本文基于 2026-12-03 配置重构后的现状撰写。

## 一、目录定位与生效机制

`.claude/hooks/` 存放 4 个 PHP 脚本，由 `.claude/settings.json` 的 `hooks` 段接线，在 Claude 工具调用的生命周期节点上自动执行：

| 事件 | 触发时机 | 本项目脚本 |
|---|---|---|
| SessionStart | 会话启动/恢复/清屏/压缩后 | module-context.php |
| PreToolUse(Bash) | 每次 Bash 命令执行**前** | guard-database.php |
| PostToolUse(Edit\|Write) | 每次文件编辑/创建**后** | format-php.php、check-db-binding.php |

通用协议：输入为 stdin JSON（含 `tool_input`），输出约定——

- **exit 0**：放行/静默；
- **exit 2**：PreToolUse 下=**阻断该工具调用**，stderr 展示给 Claude；PostToolUse 下=非阻断的 stderr 提醒（Claude 可自行修复）；
- SessionStart 的 **stdout** 直接注入上下文。

选 PHP 而非 shell 的好处：与项目技术栈一致、可复用 Laravel 无关的纯 PHP 逻辑、跨平台。脚本均为零依赖、只读仓库文件（不碰数据库）。

## 二、各文件详解

### 1. module-context.php —— SessionStart 项目简报

- **职责**：每次会话开始向 Claude 注入一段紧凑的项目实况，替代"AI 自己摸索项目结构"。
- **输出内容**：
  - 项目一句话定位：Laravel 13 API-only 后端，nwidart/laravel-modules 多模块（根 `Modules/`），一模块一库（默认 MySQL）；
  - 规则/技能索引（`.claude/rules/` 四条 + 三个项目技能）；
  - 当前默认连接名（只解析 `.env` 的 `DB_CONNECTION`，**绝不输出凭据**；本机当前为 sqlite）；
  - 模块地图：扫描 `Modules/*` 目录，逐模块给出启停状态（读 `modules_statuses.json`）、对应连接 `mod_<snake>` 是否已在 `config/database.php` 接线（缺失则标 MISSING）、路由前缀 `api/v1/<kebab>`、迁移命令；
  - 孤儿连接检测（配了连接却无对应模块）；
  - 无模块时的引导（`/project:make-module`）+ 生命周期提示（`module:list/enable/disable`，禁止手注册 provider）。
- **价值**：模块数量增长后，会话冷启动即可知道全貌，避免"在错误目录建模块/忘接连接"这类错误。

### 2. guard-database.php —— PreToolUse 数据库安全闸

- **职责**：拦截破坏性数据库命令。匹配正则覆盖 `db:wipe`、`migrate:fresh`、`migrate:reset`、`migrate:rollback`、`schema:dump`。
- **放行条件**：解析 `.env` 的 `APP_ENV`，属于 `local/testing/dev/development` 时放行（开发机允许重建）；否则 **exit 2 阻断**，stderr 说明"该命令会 DROP/ALTER 数据且当前环境为 X"，并给出人工执行的建议。
- **定位**：与 settings.json 的 deny 清单构成双保险——deny 拦 `--force` 变体，本钩子拦其余形态并做环境判断。多库系统里一条 wipe 可波及所有模块库，这是最重的一道护栏。

### 3. format-php.php —— PostToolUse 自动格式化

- **职责**：Claude 每次编辑/创建 `.php` 文件后立即对该文件跑 `vendor/bin/pint --quiet`，保证任何进入仓库的 PHP 都符合项目风格。
- **细节**：跳过 vendor 与项目外路径；pint 不可执行时静默跳过；失败仅提示（advisory），**从不阻断**——格式化问题不应打断工作流。
- **已知特性**：连续多次 Edit 之间它也会触发，偶尔会把上一步暂时未使用的 use 语句格式掉（项目记忆已记录该现象），因此新类落盘后需要 `composer dump-autoload`。

### 4. check-db-binding.php —— PostToolUse 连接绑定提醒

- **职责**：多库约定的"实时哨兵"。Claude 新写模块文件后检查是否声明了数据库连接，路径匹配（本次重构后更新）：
  - `Modules/<Name>/database/migrations/*.php`（迁移）
  - `Modules/<Name>/app/Models/*.php`（模型，注意 nwidart 的模型在模块 `app/` 下）
- **判定**：内容含 `$connection` 或 `Schema::connection(` 即视为已绑定；缺失则 exit 2 给出 stderr 提醒，点名应写的 `protected $connection = 'mod_<snake>';` 并指向 multi-database 规则。
- **必要性升级**：nwidart 的 `ModuleServiceProvider::boot()` 会把已启用模块的迁移自动装载进全局 migrator——每条迁移的 `$connection` 声明是"无论谁执行都落在正确库"的兜底，本钩子保证 AI 不会漏写。（文件不存在时静默通过，只提醒真实落盘的文件。）

## 三、钩子与规则/代理体系的配合

| 环节 | 保障手段 |
|---|---|
| 事前（上下文） | module-context 注入项目实况 + rules 常驻约束 |
| 事中（写库前） | guard-database 阻断破坏性命令 |
| 事后（写文件后） | format-php 保风格 + check-db-binding 保连接绑定 |
| 收尾（任务级） | api-reviewer 代理终审 + module-doctor 命令体检 |

即：**钩子管"每一次工具调用"的粒度，代理/命令管"每一个任务"的粒度**，规则管"认知"层。

## 四、与旧版（多商户方案）的差异

- module-context.php 全文重写：模块目录 `app/Modules` → `Modules`，新增 `modules_statuses.json` 启停状态与孤儿连接检测，简介去掉 multi-merchant 字样，命令提示改指 `module:make`/`module:migrate`；
- check-db-binding.php：两条路径正则更新为新目录结构（其余逻辑不变）；
- guard-database.php、format-php.php：无商户/路径引用，**未改动**。
