# 需求3 分析：.claude/skills/ 目录

> 日期：2026-12-03
> 需求来源：`.requirements/info/ai.txt` 需求3（第七项）
> 本文基于 2026-12-03 配置重构（nwidart 化、去商户）后的现状撰写。

## 一、目录定位与生效机制

`.claude/skills/` 存放**技能包**：每个子目录一个技能，入口是 `SKILL.md`（frontmatter 含 `name` + `description`），可选 `references/`、`rules/` 放深加载材料。生效机制：

- **按描述匹配调用**：任务命中 `description` 中的触发条件时，Claude 用 Skill 工具激活技能，把 SKILL.md 正文载入当前回合——是"用时才载入的过程性知识"；
- **references/ 惰性加载**：SKILL.md 正文只放流程，模板/速查放 references，正文里点名引用，需要时才读——控制上下文成本；
- 与 `.claude/rules/` 的分工：**规则=常驻约束**（"必须怎么做"），**技能=按需方法论**（"这件事分几步做、模板长什么样"）。CLAUDE.md 的 "Skills Activation" 条款要求 AI 进入相关领域必须主动激活。

目录里有两类技能：**项目自建 3 个**（本次已全部重构为 nwidart 方案）+ **Laravel Boost 自带 5 个**（`laravel/boost` 包提供，作者 metadata 为 laravel，勿手工改动）。

## 二、项目自建技能（3 个，均已 nwidart 化、去商户）

### 1. create-module —— 创建新模块

- **触发**：新增一个有边界的业务能力域。
- **流程**（七步）：名称规范化（StudlyCase 单数）+ `module:list` 查重 → `php artisan module:make <Name> --api --no-interaction` 确定性生成（自动注册 + dump-autoload，明确"永不碰 bootstrap/providers.php"）→ **生成后规范化**（路由文件改 `auth:sanctum` + `v1/<kebab>`、删多余 web.php；Provider/module.json 保持原样）→ 数据库接线交接给 add-module-database 约定 → 扩展类一律用 `module:make-*` 生成器（先 `--help` 查签名）→ 验证（module:list / route:list / config:show / pint / 全量测试）→ 汇总（文件清单、连接名、路由前缀、迁移命令）。
- **`references/module-template.md`**：规范化后的路由文件模板、生成的 Provider 形态（继承 `ModuleServiceProvider`）、带 `$connection` + `newFactory()` 的模型模板、首迁移模板、`config/database.php` 连接片段、注意事项（statuses 文件提交、勿动根 composer autoload 等）。

### 2. api-endpoint —— 实现一个 REST 端点

- **触发**：在任何 `Modules/<Name>` 模块内新增/扩展 API 资源。
- **流程**（十步）：确认模块存在 → 模型+迁移（`module:make-model`，声明 `$connection`）→ 路由（模块 routes 文件内 `apiResource`）→ 每写操作一个 FormRequest → 薄控制器 → Service（单库事务 `DB::connection('mod_<snake>')->transaction`）→ Resource → 工厂（模块命名空间 + `newFactory()` 配对）→ 特性测试（三用例 + 信封断言，可委托 test-writer 代理）→ 验证（route:list / module:migrate 先问 / pint / 跑测试）+ api-reviewer 终审。
- **`references/endpoint-template.md`**：路由片段、StoreRequest、控制器（构造器注入 Service、`HasMiddleware`）、Service、Resource、模块工厂全模板——全部 `Modules\<Name>\` 命名空间，**已无任何 merchant 字段**（旧版模板中的 `merchant.resolve`、`forMerchant()` 均已删除）。

### 3. add-module-database —— 接线模块数据库

- **触发**：新建/更换模块数据库（含切换驱动 mysql/pgsql/mariadb/sqlite/sqlsrv）。
- **流程**（五步）：定范围（连接名 `mod_<snake>`、env 前缀、查重改不重加）→ 从 `config/database.php` 对应驱动**原生块**派生完整键集 → env 文件（`.env.example` 安全默认；真实值仅用户提供了才进 `.env`，不回显）→ 绑定代码（模型/迁移 `$connection` + 迁移命令 `module:migrate <Name> --database=mod_<snake>`）→ 验证（config:clear/show、module:migrate-status、全量测试）。
- **`references/driver-notes.md`**：五类驱动的键差异速查（mysql 的 unix_socket、pgsql 的 search_path、sqlite 的 `:memory:` 与外键开关、sqlsrv 需 pdo_sqlsrv 扩展）+ env 变量命名矩阵。无路径引用，本次未改动。

## 三、Boost 自带技能（5 个，随 laravel/boost 提供）

| 技能 | 作用 | 结构 |
|---|---|---|
| **laravel-best-practices** | 写/审/重构 Laravel PHP 代码时的最佳实践索引（含"一致性优先于理论更优"原则：先看项目既有模式） | SKILL.md + 19 个 `rules/*.md`（按关注点分文件：eloquent、migrations、routing、validation、security、db-performance、queue-jobs、caching…），用到哪个读哪个 |
| **testing-best-practices** | 测试设计与评审：测什么（可观察行为/每个变更分支）、断言选择、依赖隔离、HTTP/安全边界、套件性能 | SKILL.md + 9 个 `rules/*.md`（assertions、endpoint-tests、isolation、naming…） |
| **tailwindcss-development** | 前端 Tailwind 工具类编写（v4）——本项目 API-only，属低频备用 | 单 SKILL.md |
| **deploying-to-cloud** | Laravel Cloud 部署/资源/CLI 操作（CLAUDE.md 的 deployments 分区点名激活） | SKILL.md + reference/checklists.md |
| **infer-conventions** | **仅用户显式调用**（`disable-model-invocation: true`）：约 49 个维度扫描应用真实写法，把"项目惯例"用 Boost 的 record-rule 工具沉淀进 `.ai/rules/`（记录现状而非改进现状） | SKILL.md + references/checklist.md |

## 四、技能 × 规则 × 命令的协同（以建模块为例）

```
/project:make-module（命令：编排入口）
   └─ create-module 技能（方法论：七步流程）
        ├─ .claude/rules/multi-module.md（约束：模块怎么组织）
        ├─ .claude/rules/multi-database.md（约束：连接怎么接）
        └─ module-architect 代理（独立上下文执行）
```

## 五、与旧版（多商户方案）的差异

三个自建技能全部重写：模块根目录与命名空间从 `app/Modules`/`App\Modules` 改为 `Modules`/`Modules\<Name>`；脚手架从"AI 手工搭骨架"改为 `module:make --api` 确定性生成 + 生成后规范化；Provider/路由挂载机制改述为 nwidart 的 `ModuleServiceProvider` + `RouteServiceProvider`；模板删除全部商户元素（`merchant.resolve`、`merchant_id`、`forMerchant()`）；新增模块工厂命名空间与 `newFactory()` 配对约定；迁移命令统一为 `module:migrate` 族。Boost 自带技能不涉及项目架构，未做任何改动。
