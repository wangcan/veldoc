# 需求2 处理结果：项目 MCP 配置与说明

> 日期：2026-11-30
> 需求来源：`.requirements/ai/ai.txt` 需求2（第二项）
> 任务：结合项目当前技术栈，为项目再配置几个 MCP，并介绍各 MCP 的特点与作用

## 一、选型依据（项目技术栈）

| 技术栈事实 | 推导出的 MCP 需求 |
|---|---|
| Laravel 13 / PHP 8.4 纯后端 API | Laravel 生态文档已有 Boost `search-docs`，但**非 Laravel 生态库**（PHPUnit/Pint/PHPStan/JS 工具等）缺通用最新文档 → **context7** |
| 多模块多数据库，默认 MySQL，模块可用 pgsql/sqlite 等异构库 | 需要独立于应用的数据库检查工具（建库、跨库巡检、看应用未配置的库） → **mysql**、**postgres** |
| 代码托管在 **Gitee**（`git@gitee.com:acanstudio/new-laravel.git`） | 需要 Gitee 仓库协作（issue/PR/仓库管理），GitHub MCP 不适用 → **gitee** |
| 已有 `laravel-boost` MCP（Boost 安装生成） | 保留，与新增项互补 |

最终 `.mcp.json` 共 **5 个 MCP 服务器**：`laravel-boost`（原有）+ `context7`、`mysql`、`postgres`、`gitee`（本次新增 4 个）。

## 二、各 MCP 的特点与作用

### 1. laravel-boost（原有，本项目专属）

- **特点**：Laravel 官方 Boost 包自带，`php artisan boost:mcp` 启动（基于 laravel/mcp 框架）；工具与**本项目 composer.lock 里的包版本**绑定，返回版本匹配的文档与真实数据库状态。
- **作用**：9 个工具——`search-docs`（Laravel 生态版本文档检索）、`database-connections`/`database-query`/`database-schema`（走应用连接配置，**能直接看到并查询各模块的 `mod_*` 连接**）、`last-error`/`read-log-entries`/`browser-logs`（错误与日志）、`get-absolute-url`、`record-rule`（规则沉淀）。
- **凭据**：无需（复用应用自身配置）。
- **验证**：✅ 已实测握手并枚举全部工具（详见 `intro-boost.md`）。

### 2. context7（新增：通用最新文档）

- **特点**：Upstash 维护的文档检索 MCP（v4.9.1），覆盖**任何主流库/框架**的**最新版文档**（Laravel、PHPUnit、Pint、Vite……）；免密钥即可使用（免费额度），`npx` 按需拉起。与 Boost `search-docs` 互补：Boost 管 Laravel 生态版本匹配，context7 管其余一切库。
- **作用**：AI 写代码前查一手最新 API，避免训练数据过时导致的"幻觉 API"（比如 PHPUnit 12 断言签名、Pint 配置格式）。
- **凭据**：无需。
- **验证**：✅ 已实测 `initialize` 握手成功（serverInfo: Context7 4.9.1）。

### 3. mysql（新增：MySQL 只读巡检，多库模式）

- **特点**：`@benborla29/mcp-server-mysql`（v2.0.9），默认 **READ-ONLY + 多库模式**（可在一次会话里查询多个 database）；独立于 Laravel 应用配置——**应用还没配置连接的新模块库也能先建好、查结构**。本机 3306 已有 MySQL 服务在运行（实测端口可达）。
- **作用**：多模块多 MySQL 库场景的统一检查口：建库、查各模块库表结构、跨库核对一致性；与应用内 Boost 数据库工具（查已配置连接）互补。
- **凭据**：`MYSQL_MCP_PASSWORD` 环境变量（`.mcp.json` 中用 `${MYSQL_MCP_PASSWORD}` 引用，密码不落仓库）；host/port/user 默认 `127.0.0.1:3306 / root`，可用环境变量思路自行调整文件值。
- **验证**：✅ 服务器已实测握手成功（工具 `mysql_query`，READ-ONLY）；本机 MySQL 可达但需要真实密码后才能查询。

### 4. postgres（新增：PostgreSQL 只读访问）

- **特点**：MCP 官方参考实现 `@modelcontextprotocol/server-postgres`（v0.6.2，**仓库已归档**但包可用、生态使用广泛），**只读**（仅 SELECT/EXPLAIN）；连接串作为命令行参数传入。本机 PostgreSQL 18.1 正在运行（`pg_isready` 实测 accepting connections）。
- **作用**：为"模块可用不同类型数据库"中的 pgsql 路线服务——模块切到 `mod_*` pgsql 连接后，AI 可直接查该库表结构与数据做核对，不必借道 artisan/tinker。
- **凭据**：连接串当前为占位 `postgresql://postgres@127.0.0.1:5432/postgres`；本机 PG 开启 SCRAM 密码认证（实测无密码查询被拒），**需把 URI 改为带密码形式**（注意不要把真实密码提交进仓库，可改用本机不入库的本地修改或环境变量展开）。
- **验证**：✅ 服务器握手成功；实际查询因无密码而返回 SCRAM 认证错误（预期内，配置凭据后即通）。

### 5. gitee（新增：Gitee 仓库协作）

- **特点**：社区维护的 `mcp-gitee`（v1.1.0，2026-11-22 更新，MIT），声称覆盖 **Gitee API v5 全部端点**（issue、PR、仓库、组织、WebHook 等基于 axios 的 MCP 包装）。
- **作用**：本项目 remote 在 Gitee——AI 可直接查/建 issue、看 PR、管仓库，把"改完代码 → 提交记录到 issue"的闭环留在对话里完成。
- **凭据**：`GITEE_ACCESS_TOKEN` 环境变量（Gitee 个人访问令牌，`.mcp.json` 中 `${GITEE_ACCESS_TOKEN}` 引用）。未配置前服务器会启动失败，属预期。
- **验证**：✅ 服务器可启动（实测缺 token 时明确报 `GITEE_ACCESS_TOKEN environment variable is required`）；配置 token 后即可用。
- **注意**：社区包（非 Gitee 官方），代码量小（189KB）可自行审计后再配 token。

## 三、当前 .mcp.json 配置（项目根目录，随仓库提交）

```json
{
    "mcpServers": {
        "laravel-boost": { "command": "php", "args": ["artisan", "boost:mcp"] },
        "context7": { "command": "npx", "args": ["-y", "@upstash/context7-mcp"] },
        "mysql": {
            "command": "npx", "args": ["-y", "@benborla29/mcp-server-mysql"],
            "env": {
                "MYSQL_HOST": "127.0.0.1", "MYSQL_PORT": "3306",
                "MYSQL_USER": "root",
                "MYSQL_PASSWORD": "${MYSQL_MCP_PASSWORD}",
                "MYSQL_DATABASE": "new_laravel"
            }
        },
        "postgres": {
            "command": "npx",
            "args": ["-y", "@modelcontextprotocol/server-postgres",
                     "postgresql://postgres@127.0.0.1:5432/postgres"]
        },
        "gitee": {
            "command": "npx", "args": ["-y", "mcp-gitee"],
            "env": { "GITEE_ACCESS_TOKEN": "${GITEE_ACCESS_TOKEN}" }
        }
    }
}
```

密钥通过 `${VAR}` 环境变量引用（Claude Code 在 `.mcp.json` 中支持环境变量展开），**令牌/密码永不提交进仓库**。使用前在 shell 导出：

```sh
export MYSQL_MCP_PASSWORD='***'      # mysql MCP
export GITEE_ACCESS_TOKEN='***'      # gitee MCP（Gitee → 设置 → 私人令牌）
```

## 四、生效机制

1. **加载**：Claude Code 会话启动时读取项目根 `.mcp.json`，拉起全部 stdio 服务器（首次 npx 会联网下载包，本机 npm 走腾讯镜像，实测可达）。
2. **自动启用**：`.claude/settings.json` 已设 `enableAllProjectMcpServers: true`（上轮需求1 配置），项目级 MCP **免确认**接入。
3. **查看状态**：会话内 `/mcp` 命令可查看各服务器连接状态、工具清单，并可重新认证。
4. **调用方式**：AI 在需要时自动调用（如写 SQL 前先 `mysql` 查表结构、改 PHPUnit 断言前查 `context7`）；工具与其他工具一样受权限系统管控。

## 五、验证状态汇总

| MCP | 握手/启动 | 实际可用性 | 待办 |
|---|---|---|---|
| laravel-boost | ✅ 实测 | ✅ 完全可用（无需凭据） | — |
| context7 | ✅ 实测 | ✅ 完全可用（免密钥） | — |
| mysql | ✅ 实测 | ⚠️ 已启动，查询需 `MYSQL_MCP_PASSWORD` | 导出 MySQL 密码 |
| postgres | ✅ 实测 | ⚠️ 已启动，本机 PG 需 SCRAM 密码 | 连接串补密码（勿提交） |
| gitee | ✅ 实测 | ⚠️ 启动即需 `GITEE_ACCESS_TOKEN` | 导出 Gitee 私人令牌 |

（验证方法：对每个服务器以 JSON-RPC `initialize`/`tools/list` 冒烟测试，记录于本会话。）

## 六、注意事项与可选扩展

- **只读优先**：mysql/postgres MCP 默认只读，正合"巡检"定位；数据变更仍走 artisan 迁移与应用代码。
- **归档包提示**：`@modelcontextprotocol/server-postgres` 属官方参考实现归档仓库（npm 安装时会提示 deprecated）；如后续需要更活跃的替代，可关注社区 Postgres MCP（如 Postgres MCP Pro 等）再替换。
- **社区包审计**：`mcp-gitee` 为个人维护包，接入令牌前建议快速审一遍其源码（包体很小）。
- **可选扩展**（未配置，按需自取）：团队迁到 GitHub 时可加官方 GitHub MCP（需 PAT）；上 Sentry 后可加 Sentry MCP（读线上异常）；Redis/缓存引入后再考虑对应 MCP。
