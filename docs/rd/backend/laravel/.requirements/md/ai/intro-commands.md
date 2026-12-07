# 需求3 分析：.claude/commands/ 目录

> 日期：2026-12-03
> 需求来源：`.requirements/info/ai.txt` 需求3（第四项）
> 本文基于 2026-12-03 配置重构（nwidart 化、去商户）后的现状撰写。

## 一、目录定位与生效机制

`.claude/commands/` 存放**自定义斜杠命令**，每个 `.md` 文件一个命令，以 `/project:<文件名>` 形式调用（如 `make-module.md` → `/project:make-module`）。frontmatter 三要素：

- `description`：命令用途（Claude 也会据此判断在相关任务中主动建议使用）；
- `argument-hint`：参数提示（显示在输入界面，如 `<ModuleName> [driver]`）；
- `allowed-tools`：命令执行期间允许的工具白名单。

命令体是给主会话的"执行剧本"：`$1`/`$2`/`$3` 是位置参数占位符，剧本本身负责流程编排、委托子代理、事后验证与汇报。缺参数时一律先问再动（各命令结尾都有防呆条款）。

4 个命令对应模块生命周期的四个高频动作：**建模块 → 建端点 → 接数据库 → 体检**。

## 二、各文件详解

### 1. make-module.md —— `/project:make-module <Name> [driver]`

模块脚手架总入口。
- 流程：无 driver 参数默认 mysql 但先确认 → **委托 `module-architect` 代理**（带上模块名、驱动、规则与技能指针）→ 代理完成后主会话亲自复核：`module:list`、`route:list --path=api`、`config:show database.connections.mod_<snake>`、`pint --dirty` → 汇总（路径、连接名、路由前缀、迁移命令 `module:migrate <Name> --database=mod_<snake>`）并建议下一步 `/project:make-endpoint $1 <Resource>`。
- `$1` 为空时先问模块名与它承载的业务边界。

### 2. make-endpoint.md —— `/project:make-endpoint <Module> <Resource> [actions]`

端点实现总入口（默认 `index,store,show,update,destroy`）。
- 流程：预检模块存在（`Glob Modules/$1/**`，缺失则建议先 make-module）→ **按 `api-endpoint` 技能**端到端实现（模型+迁移声明 `$connection`、FormRequest、薄控制器、Service、Resource、工厂带 `newFactory()`；路由写在模块 `routes/api.php` 的 `auth:sanctum` + `v1/<kebab>` 组内；迁移前先问）→ **委托 `test-writer`** 写三用例测试（happy/422/401，信封断言）→ **委托 `api-reviewer`** 终审并修复发现 → 最终验证（`route:list --path=api/v1/<kebab>`、跑模块测试、Pint）。
- `$2` 为空时先问资源名与动作集。

### 3. add-database.md —— `/project:add-database <Module> <driver>`

模块数据库接线入口（驱动 mysql|pgsql|mariadb|sqlite|sqlsrv，默认 mysql）。
- 流程：校验模块存在于 `Modules/`、驱动合法 → **委托 `database-connector` 代理** → 复核展示（`config:clear` + `config:show database.connections.mod_<snake>`、`module:migrate-status $1 --database=...` 只看状态不执行）→ 汇总配置数组、env 变量名（值脱敏）与确切迁移命令。
- 底线：不动核心连接、不回显密码、不跑破坏性命令。

### 4. module-doctor.md —— `/project:module-doctor [Module]`

只读健康体检（`$1` 限定单模块，缺省扫全部 `Modules/*`）。
- 七项检查：① `module:list` 状态与 `modules_statuses.json` 一致性、`module.json` providers 与磁盘一致；② `mod_<snake>` 连接接线与 env 变量（只报名不报值）；③ 模型/迁移 `$connection` 绑定（Grep）；④ `route:list --path=api/v1/<kebab>`；⑤ `module:migrate-status`（连不上服务器则优雅降级为配置级状态）；⑥ 骨架卫生（无 `routes/web.php`、无前端文件、路由组规范）；⑦ `pint --test`（只报不修）。最后跑一次全量测试冒烟。
- 输出：每模块一张 `检查 → ✅/⚠️/❌` 表格 + 按优先级排序的修复清单；**只建议不代改**（用户要求才修）。

## 三、命令、技能、代理的三层分工

| 层 | 载体 | 职责 |
|---|---|---|
| 命令（本目录） | `commands/*.md` | **编排**：参数解析 → 委托 → 复核 → 汇报，是用户侧的入口 |
| 技能 | `skills/*/SKILL.md` | **方法论**：某类任务的步骤与模板（api-endpoint 的十步流程等） |
| 代理 | `agents/*.md` | **执行体**：独立上下文中干活（造/测/审/接线） |

一条命令典型地串起三者：如 make-endpoint 命令 → api-endpoint 技能提供步骤 → test-writer/api-reviewer 代理分别承担测试与审计。

## 四、与旧版（多商户方案）的差异

- make-module：从"委托 module-architect 手工搭骨架"改为"module:make 确定性生成 + 规范化"，验证命令换成 `module:list`；
- make-endpoint：测试从四用例（含跨商户拒绝）收敛为三用例；新增信封断言要求；
- add-database：模块存在性检查从 `app/Modules/` 改为 `Modules/`；状态命令改 `module:migrate-status`；
- module-doctor：检查项整体换新（provider 注册检查从 `bootstrap/providers.php` 改为 `module.json` + 启停状态；"租户安全"检查替换为"骨架卫生"检查）。
