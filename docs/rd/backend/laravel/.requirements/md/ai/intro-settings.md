# 需求3 分析：.claude/settings.json 与 .claude/settings.local.json

> 日期：2026-12-03
> 需求来源：`.requirements/info/ai.txt` 需求3（第二项）
> 本文基于 2026-12-03 配置重构后的现状撰写。

## 一、两个文件的定位与优先级

| 文件 | 提交状态 | 作用域 |
|---|---|---|
| `.claude/settings.json` | **提交 git，团队共享** | 项目级设置：MCP 开关、权限、钩子接线 |
| `.claude/settings.local.json` | **git 忽略（.gitignore 第 8 行）** | 个人本地覆盖，只影响本机 |

Claude Code 按 用户级 → 项目级 → 本地级 逐层合并，后者覆盖前者。本项目两级各有分工：共享设置保证全团队同样的安全护栏与自动化，本地设置承载个人差异（如本机装了 mysql/psql CLI）。

## 二、settings.json 内容详解

### 1. `enableAllProjectMcpServers: true`

自动批准项目 `.mcp.json` 里声明的全部 MCP 服务器（当前：laravel-boost、context7、mysql、postgres、gitee），会话启动即可用，无需逐个确认。

### 2. `permissions.allow`（免确认白名单）

| 模式 | 意图 |
|---|---|
| `Bash(php artisan *)` / `Bash(php artisan)` | 所有 Artisan 操作免确认（含 `module:make`、`module:migrate`、`module:list` 等 nwidart 命令族） |
| `Bash(vendor/bin/pint *)` / `Bash(vendor/bin/phpunit *)` | 格式化与测试免确认 |
| `Bash(composer install *)` / `Bash(composer dump-autoload *)` / `Bash(composer show *)` / `Bash(composer validate *)` | Composer 的**只读/无损**操作免确认；`dump-autoload` 是本次为 nwidart 新增的（`module:make` 生成模块后必需，规则要求模块 composer.json 变更后重跑） |
| `Bash(git status*)` / `git diff*` / `git log*` / `git show*` | git 只读操作免确认 |

注意**故意不放行**的：`composer require/update`（改依赖必须人工确认，与 CLAUDE.md "不改依赖"呼应）、`git commit/push`（外发动作需确认）。`php artisan *` 虽覆盖了 `migrate` 等写库命令，但破坏性形态由下方 deny 清单 + guard-database 钩子拦截，且各命令/技能的流程约定"迁移前先问用户"。

### 3. `permissions.deny`（硬拒绝清单）

- `Bash(php artisan db:wipe --force*)`、`migrate:fresh/reset/rollback --force*`：多库系统里一条命令可抹掉所有模块数据，直接禁用（另有 PreToolUse 钩子兜底，见 intro-hooks.md）。
- `Read(.env.production)` / `Read(.env.live)` / `Read(.env.backup)`：防止生产密钥进入上下文。

### 4. `hooks`（自动化钩子接线）

| 事件 | matcher | 脚本 | 作用 |
|---|---|---|---|
| SessionStart | （全部） | `php .claude/hooks/module-context.php` | 每次会话注入项目简报（模块/连接地图） |
| PreToolUse | `Bash` | `php .claude/hooks/guard-database.php` | 拦截破坏性数据库命令 |
| PostToolUse | `Edit\|Write` | `php .claude/hooks/format-php.php` + `php .claude/hooks/check-db-binding.php` | 编辑后自动 Pint + 模块文件 `$connection` 绑定提醒 |

钩子本体是 4 个 PHP 脚本（详见 intro-hooks.md），此处只负责"何时触发谁"。

## 三、settings.local.json 内容详解

仅一段 `permissions.allow`：

```
Bash(mysql *), Bash(mysqldump *), Bash(mysqladmin *), Bash(psql *), Bash(pg_dump *)
```

放行本机的 MySQL/PostgreSQL 命令行客户端——多数据库项目（核心 + 每模块 `mod_<name>`，驱动可不同）经常需要手工查看某个模块库，写在本地图省确认且不污染团队配置。因为数据库凭据/主机是环境相关的，这类放行不适合提交。

## 四、所起到的作用

1. **安全护栏**：deny 清单 + guard-database 钩子构成双保险，防止 AI 一条命令抹库或读走生产密钥。
2. **效率**：高频只读/无损操作免确认，AI 工作流（make 模块 → dump-autoload → 测试 → Pint）可以全自动跑完。
3. **团队一致性**：共享 hooks 保证每个人（以及每个 AI 会话）拿到同样的项目上下文简报与同样的格式化/审计自动化。
4. **本地弹性**：个人环境差异（DB CLI）走 local 文件，团队基线不被稀释。
