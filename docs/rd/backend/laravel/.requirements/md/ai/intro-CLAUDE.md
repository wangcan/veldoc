# 需求3 分析：CLAUDE.md（项目根目录）

> 日期：2026-12-03
> 需求来源：`.requirements/info/ai.txt` 需求3（第一项）
> 本文基于 2026-12-03 配置重构（引入 nwidart/laravel-modules、取消多商户）后的现状撰写。

## 一、文件定位与生效机制

`CLAUDE.md` 是 Claude Code 的**项目级指令文件**：每次会话启动时整体注入上下文，是所有 AI 行为的"第一优先级基线"，无需任何触发条件。项目里同时存在三层指令体系，分工如下：

| 层 | 载体 | 性质 |
|---|---|---|
| 通用基线 | `CLAUDE.md`（本文件） | Laravel Boost 生成的 Laravel 通用规范，随 `laravel/boost` 包维护 |
| 项目架构 | `.claude/rules/*.md` | 本项目特有约定（多模块/多库/API/测试），人工维护 |
| 动态沉淀 | `.ai/rules/`（Boost 管理） | AI 用 record-rule 工具写入的踩坑/风格记录，目前无内容 |

当前 `CLAUDE.md` 全文是一个 `<laravel-boost-guidelines>` 块，共 6 个分区，**不含任何商户/模块架构内容**（这些在 `.claude/rules/`），因此本次需求调整无需改动它。

## 二、内容分区详解

### 1. foundation rules（基础约束）

- **版本先行**：应用跑在 PHP 8.4 的 Laravel 13 上；依赖任何包 API 前先用 `composer show --direct` 确认安装版本，禁止凭记忆假设版本。
- **技能激活**：项目在 `**/skills/**` 下有领域技能，**进入对应领域必须主动激活技能**，不许等到卡住才用。
- **惯例优先**：新建/编辑文件前先看同目录兄弟文件的结构、写法、命名；变量方法用描述性命名；先复用已有组件再写新的。
- **验证脚本禁令**：测试已覆盖的功能不许再写验证脚本或 tinker 验证。
- **架构护栏**：不新建根目录层级的文件夹、不改依赖（未经批准）。
- **文档克制**：只有用户明确要求才创建文档文件。

### 2. boost rules（Laravel Boost 工具与文档检索）

- 优先用 Boost MCP 工具而非手工方式：`database-query`（只读查询）、`database-schema`（建迁移前看表结构）、`get-absolute-url`（对外分享 URL 前）、`browser-logs`（浏览器日志）。
- **search-docs 纪律**：改动依赖 Laravel 生态 API/行为/版本语法前先检索文档；用多组宽泛主题词查询；已充分的结果直接复用不重复查。

### 3. php rules（PHP 代码风格）

- 控制结构必须花括号（单行也要）；构造器属性提升；显式返回类型 + 参数类型声明；Enum 键 TitleCase；PHPDoc 优先于行内注释；PHPDoc 用 array shape 类型。

### 4. deployments rules（部署）

- Laravel Cloud 是默认部署方向；涉及 Cloud 部署/资源/CLI 时必须激活 `deploying-to-cloud` 技能。

### 5. laravel/core rules（"用 Laravel 的方式做事"）

- 一律用 `php artisan make:*` 生成文件；Artisan 命令带 `--no-interaction`；新模型同时建工厂和 seeder；API 默认 Eloquent API Resource + 版本化；链接用命名路由 + `route()`；测试用工厂造数。

### 6. pint / phpunit rules（格式化与测试）

- 改过 PHP 文件后必须跑 `vendor/bin/pint --dirty --format agent`（直接修，不用 `--test`）。
- PHPUnit：`php artisan make:test --phpunit {Name}`（名字不带目录前缀）；跑最窄范围的测试（文件路径/`--filter`）；测试写法参考 `testing-best-practices` 技能。

## 三、所起到的作用

1. **行为收敛**：把"版本核对、惯例优先、验证靠测试、格式必跑 Pint"等纪律固化为会话默认行为，无需用户每次提醒。
2. **与 .claude/rules/ 互补**：本文件管"怎么写 Laravel"，`.claude/rules/` 管"本项目怎么组织模块/数据库/API"——后者已随需求调整重构为 nwidart 方案，前者保持稳定。
3. **入口闸门**：其中 `.ai/rules` 检查规则（进入 plan mode 或编辑文件前必须先读匹配规则）把规则体系串成强制流程。
4. **成本控制**：search-docs 纪律与"验证脚本禁令"减少无效的工具调用与文件产出。
