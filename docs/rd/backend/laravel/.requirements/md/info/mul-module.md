# 需求处理结果：多模块管理方案调研（现状 / nwidart 对比 / 备选库）

> 日期：2026-12-02
> 需求来源：`.requirements/info/task.txt`
> 数据来源：项目实际代码与配置（`composer.json`、`bootstrap/`、`app/`、`.claude/`）、
> Packagist/GitHub 实时元数据（`composer show -a`、packagist p2 API、GitHub API，2026-12-02 实测）、
> `nwidart/laravel-modules` v13.6.0 与 `internachi/modular` 3.0.2 官方 README、
> Laravel 13 官方文档（providers / packages，经 Boost search-docs 核对）

---

## 一、项目当前如何处理多模块

### 1.1 是否使用第三方多模块类库

**没有。** `composer.json` 生产依赖仅 `laravel/framework ^13.17`（实际安装 13.44.1，2026-11-24 发布）和 `laravel/tinker`，开发依赖也只有测试/工具链（pint、phpunit、boost 等），不含任何模块管理类库。

当前方案是**纯自研约定式**：Laravel 原生机制打底，靠项目规则（`.claude/rules/`）+ AI 工具链（`.claude/` 下的 skills/commands/agents）来生成和维护模块。三层构成如下。

### 1.2 当前方案的三层构成

| 层 | 载体 | 作用 |
| --- | --- | --- |
| Laravel 原生机制 | `composer.json` 的 `App\ => app/` PSR-4；每模块一个 ServiceProvider；`bootstrap/providers.php` | 模块放在 `app/Modules/<Name>/`，命名空间 `App\Modules\<Name>\...` 随 `App\` 映射**自动可加载，无需改 composer.json**；Provider 用 `loadMigrationsFrom()`（Laravel 13 仍在，`vendor/.../ServiceProvider.php:277`）+ `Route::middleware('api')->prefix('api/v1/<kebab>')` 挂载路由 |
| 约定规则 | `.claude/rules/` 5 个文件：`multi-module.md`、`multi-database.md`、`multi-tenant.md`、`laravel-api.md`、`testing.md` | 规定模块目录结构、命名、`mod_<name>` 数据库连接、`merchant_id` 隔离、分层约定、测试覆盖要求（含跨商户拒绝用例） |
| AI 工具链 | `.claude/commands/`（make-module、make-endpoint、add-database、module-doctor）；`.claude/agents/`（module-architect、database-connector、api-reviewer、test-writer）；`.claude/skills/`（create-module、add-module-database、api-endpoint） | 脚手架：`make-module` 委托 module-architect agent 按 create-module 技能模板生成全套骨架（provider、routes、migrations、`mod_` 连接接线），并自检 `route:list` / `config:show` / `pint` / `test` |

### 1.3 落地进度（重要背景）

架构已完整定义，但**尚未落地第一个模块**：

- `app/Modules/` 目录不存在（当前 0 个模块）；
- `bootstrap/providers.php` 仅注册 `AppServiceProvider`；
- `config/database.php` 无任何 `mod_*` 连接；
- `routes/api.php` 文件尚不存在。

即：这是一套刚定义、准备随首个业务模块一起验证的方案。

### 1.4 当前模式的优缺点

**优点：**

1. **零依赖、零魔法**——不动 composer autoload 流程，不引入 composer 插件；模块就是普通 Laravel 代码，调试与框架升级无第三方耦合。
2. **与本项目核心复杂度深度耦合**——多数据库（每模块 `mod_<name>` 连接、migration 声明 `$connection`、显式 `migrate --database=... --path=...`）和多商户隔离（`merchant_id` + `MerchantScope` + `MerchantContext`）是本项目特有的横切设计，**已沉淀进规则和技能模板**，任何第三方模块库都不管这些。
3. **代码即标准 Laravel**——`App\Modules\...` 命名空间、标准 Provider/FormRequest/Resource，新人零学习成本；未来要把某模块剥离成独立 composer 包，复制目录改命名空间即可。
4. **AI 工具链强制一致性**——模板固定目录结构，module-doctor / api-reviewer 负责事后审计，团队内"用 AI 的开发者"产出一致。

**缺点：**

1. **无确定性脚手架命令**——生成依赖 AI 执行技能，输出质量依赖模型执行；不用 AI 的开发者只能手抄模板。
2. **无运行时模块元数据**——没有 `module:list` / 状态查询；模块"启用"等价于 provider 是否注册，无法按模块启停。
3. **边界靠约定与 review**——跨模块直接引用另一模块的模型不会被任何工具阻止，只能靠规则 + api-reviewer 审计（第三方库同样不解决，见第四节）。
4. **自维护成本**——结构、命令、文档全部内部维护，无社区生态背书。

---

## 二、对比当前模式与 nwidart/laravel-modules（需求 1 后半）

### 2.1 nwidart/laravel-modules 概况（2026-12-02 实测）

| 项 | 值 |
| --- | --- |
| 最新版本 | **v13.6.0**（2026-11-26 发布，6 天前） |
| Laravel 兼容 | 官方版本表：Laravel 13 → `^13.0`（v12 ↔ Laravel 12，v11 ↔ Laravel 11.33+） |
| PHP 要求 | `^8.3`（本项目 8.4.16 ✅）；扩展 `ext-dom`/`ext-json`/`ext-simplexml`（本机均已加载 ✅） |
| 活跃度 | GitHub 6243 stars、累计约 2038 万下载、最近 push 2026-11-27、仅 5 个 open issue、未归档 |
| 机制 | 模块位于项目根 `Modules/`，每个模块 = 一个"小 Laravel 包"（`app/`、`config/`、`database/`、`resources/`、`routes/`、`tests/`、`composer.json`、`module.json`、`package.json`、`vite.config.js`） |
| 注册 | 自动扫描模块并注册其 ServiceProvider，按 activator（默认 JSON 文件）控制启用/禁用，仅启用的模块 boot |
| 命令 | `module:make` 及 `module:make-controller` / `make-model` / `make-migration` 等生成器族；`module:list` / `module:enable` / `module:disable` |
| 自动加载 | 依赖 `wikimedia/composer-merge-plugin`（需在 `composer.json` 配 `merge-plugin.include: Modules/*/composer.json` 并 `allow-plugins`）；v11 起无需再手写 `Modules\` PSR-4 条目 |

### 2.2 机制逐项对比

| 维度 | 当前方案（约定式） | nwidart/laravel-modules v13 |
| --- | --- | --- |
| 模块目录 | `app/Modules/<Name>/`，`App\Modules\` 命名空间 | 根目录 `Modules/<Name>/`，独立命名空间（路径/命名空间可配置） |
| 自动加载 | 复用根 `App\` PSR-4，composer.json 永不改动 | composer-merge-plugin 合并每个模块的 composer.json，**新增模块后必须 `composer dump-autoload`**，且依赖插件被 allow |
| Provider 注册 | 手工/`make:provider` 自动写入 `bootstrap/providers.php` | 框架自动扫描注册，无需人工维护清单 |
| 脚手架 | AI 技能模板（灵活但非确定性） | `module:make*` 命令族（确定性、可脱离 AI 使用、可自定义 stubs） |
| 模块生命周期 | 无（provider 注册即生效） | `module:list` / `module:enable` / `module:disable`，运行时可插拔 |
| 迁移 | provider 内 `loadMigrationsFrom()` + **显式** `migrate --database=mod_<name> --path=app/Modules/<Name>/database/migrations` | 模块迁移自动聚合执行（面向默认连接的语义）；**无"一模块一库"概念** |
| 多数据库 | 规则强制：每模型/迁移声明 `$connection = 'mod_<name>'`，`config/database.php` 每模块一个连接 | 不涉及，需自行继续维护全部约定 |
| 多商户隔离 | `merchant_id` + `BelongsToMerchant` + `MerchantContext` + 跨租户测试强制 | 不涉及 |
| 模块内冗余物 | 无（纯 API 骨架） | 每模块自带 `package.json`、`vite.config.js`、`resources/`——对 API-only 后端是噪音 |
| 边界管控 | rules + api-reviewer agent 审计 | 官方生态有 Mortise 等边界检查工具；框架本身同样不强制 |
| 文档与生态 | 内部规则 + AI 技能 | 成熟社区文档（nwidart.github.io/laravel-modules）、7+ 年历史、海量参考项目 |
| 对 AI 工具链的影响 | 原生集成 | 需要重写全部 rules/skills/commands/agents（见 3.3） |

### 2.3 本项目视角的三个关键冲突

1. **目录与命名空间锚点不同**：本项目全套规则、技能模板都锚定 `app/Modules` + `App\Modules`。nwidart 默认根目录 `Modules/`；强行把配置指到 `app/Modules` 会让 merge-plugin 输出的 PSR-4 与根 `App\ => app/` 映射叠加，可行但别扭；若接受迁移到 `Modules/`，则 CLAUDE.md 与 `.claude/` 全套要重写。
2. **迁移模型不同**：nwidart 的模块迁移语义是"聚合各模块目录、跑默认连接"；本项目铁律是"一模块一库、显式 `--database=mod_<name>`、禁止全局 migrate 兜底"。引入 nwidart 后这部分**照样要自己维护**，其迁移命令基本用不上。
3. **多租户/多库才是本项目真正的复杂度**，而 nwidart 解决的是"脚手架命令化 + 模块生命周期 + 插件化生态"。两者解决的问题重叠面很小。

### 2.4 优劣势总结

| | 胜出方 | 说明 |
| --- | --- | --- |
| 脚手架确定性、脱离 AI 可用 | **nwidart** | `module:make*` 是普通 artisan 命令，产出可预期 |
| 模块启停/列表/运维 | **nwidart** | 当前方案无对应物 |
| 多数据库、多商户 | **当前方案** | 约定已深度集成，nwidart 不涉及 |
| autoload 流程纯净度 | **当前方案** | 无 composer 插件、无 dump-autoload 摩擦（新增类需 dump-autoload 已是本项目已知痛点） |
| API-only 贴合度 | **当前方案** | nwidart 模块骨架的前端文件全是冗余 |
| 与既有 AI 工具链协同 | **当前方案** | nwidart 需重写整套 `.claude` 资产 |
| 社区文档与长期背书 | **nwidart** | 自研约定无外部生态 |

---

## 三、能否使用 nwidart/laravel-modules 管理多模块（需求 2）

### 3.1 兼容性结论：**可以**

- v13.6.0 对应 Laravel 13（本项目 13.44.1 ✅）、PHP ^8.3（8.4.16 ✅）、`ext-dom/simplexml/json` 本机齐备 ✅；
- 安装即用：`composer require nwidart/laravel-modules`（需同意 allow-plugins 放行 merge-plugin），Provider 自动发现，无需改 `bootstrap/providers.php`；
- 模块路由照常写 `auth:sanctum` + `merchant.resolve` 中间件链，多租户层与它**不冲突**。

### 3.2 但要清楚：收益有限、成本不小

**收益：** 脚手架从"AI 生成"变为"命令生成"；模块可启停可列举；新人可依赖官方文档而非内部规则。

**成本：**

1. 目录迁移到 `Modules/`（或别扭地重配置到 `app/Modules`）+ merge-plugin 接入 + 每次新增模块 `composer dump-autoload`；
2. **重写全套 AI 资产**：`.claude/rules/` 5 个规则、create-module / add-module-database / api-endpoint 技能、module-architect agent、make-module 命令、CLAUDE.md 中模块约定——已沉淀的模板与校验流程作废重来；
3. 多数据库/多商户约定**依然全部自维护**，nwidart 在这两个最重的维度上零帮助；
4. API-only 项目里每模块的 `package.json` / `vite.config.js` / `resources/` 是纯噪音（需定制 stubs 剔除）。

### 3.3 若决定采用，落地步骤

1. `composer require nwidart/laravel-modules`，`allow-plugins` 放行 `wikimedia/composer-merge-plugin`；
2. 根 `composer.json` 的 `extra.merge-plugin.include` 加入 `Modules/*/composer.json`，`composer dump-autoload`；
3. `php artisan module:make <Name>` 生成模块（建议先发布 stubs 并裁掉前端相关文件）；
4. 模块 Provider 中保留：`Route::middleware(['api','auth:sanctum','merchant.resolve'])->prefix('api/v1/<kebab>')` 路由组；迁移**不并入** module:migrate 流程，维持显式 `migrate --database=mod_<name> --path=Modules/<Name>/database/migrations`；
5. `config/database.php` / `.env.example` 照旧按 `add-module-database` 约定加 `mod_<name>` 连接；
6. 重写 `.claude/rules/multi-module.md` 等规则与技能模板，指向新目录与 `module:make` 工作流；
7. 首个模块先行试点，`php artisan module:list` + `route:list --path=api` + 模块功能测试（含跨商户 403/404 用例）验证后再推广。

### 3.4 建议

**当前阶段不建议引入。** 理由：本项目 0 个模块、约定刚定型、核心复杂度（多库/多租户）不在 nwidart 的能力范围内，而迁移要作废整套 AI 工具链。nwidart 的真正价值场景是"**需要可插拔业务模块/第三方模块市场**（类 CMS 插件）"；本项目模块是内部业务域的组织手段，属于"用 Laravel 约定组织代码"的问题——恰是 internachi/modular 自述中"应该用我们/应该用 nwidart"的分界线（见 4.2）。

---

## 四、有没有更好的多模块管理类库（需求 3）

### 4.1 生态全景（Packagist 实测，2026-12-02）

| 包 | 最新版（发布） | Laravel 兼容 | 下载/Star | 评价 |
| --- | --- | --- | --- | --- |
| `nwidart/laravel-modules` | v13.6.0（2026-11-26） | 13 | 2038 万 / 6243 | **事实标准**，活跃维护，功能最全 |
| `internachi/modular` | 3.0.2（2026-03-23） | ^11\|^12\|^13 | 146 万 / 1214 | **最贴近 Laravel 原生约定**，见 4.2 |
| `zonneplan/laravel-module-loader` | v8.0.1（2026-11-06） | ^12\|^13（php ^8.4） | 14 万 / 24 | 极简加载器，生态太小，见 4.3 |
| `akaunting/laravel-module` | 4.0.3（2024-12-05） | 实测至 ^10 | 32 万 / 125 | ~2 年未更新，Laravel 13 无官方支持 |
| `caffeinated/modules` | v6.3.1（2021-03-26） | ^6\|^7\|^8 | 70 万 / 961 | 已停滞，不可用 |
| `pingpong/modules` | — | — | 19 万 / 588 | nwidart 的前身，官方 README 明言已停止维护 |
| `coolsam/modules` | — | — | 17 万 / 214 | nwidart 的 Filament 专用封装，不适用 API-only |
| `mhmiton/laravel-modules-livewire` | — | — | 67 万 / 236 | Livewire 集成，不适用 |
| `artem-schander/l5-modular` | 2.1.1 | Laravel 5.7+ | 25 万 / 222 | 时代久远 |

**结论：活跃且兼容 Laravel 13 的只有 3 个**——nwidart、internachi/modular、zonneplan/laravel-module-loader。

### 4.2 最值得关注的备选：`internachi/modular`

定位与 nwidart 相反：**"约定优先，模块即 Laravel 包"**。

- 模块放在 `app-modules/` 目录，以 **composer path repository + Laravel package discovery** 方式接入（每模块是真正的 composer 依赖）；
- 脚手架 `make:module`，并给**原生 `make:*` 命令加 `--module=` 选项**（make:controller/make:model/make:request… 可用自定义 stubs）；另有 `modules:cache / clear / sync / list`；
- 命令自动注册、迁移/工厂/策略/事件监听按 Laravel 包发现机制自动生效；
- **无 enable/disable**（它明确说：要"动态启停的第三方插件式模块"请用 nwidart；要"组织大项目、贴合 Laravel 约定"用 Modular）；
- 代价：每新建模块需要 `composer update modules/<name>`（path repo 解析）；运行时依赖 `composer/composer`；更新节奏较慢（最新版距今 9 个月）。

对本项目而言，它是最"顺"的引入方向（同样走 Laravel 约定、规则改写量最小），但每模块一次 composer update 对当前 AI 工作流是净增摩擦，而它对多库/多租约同样零帮助。

### 4.3 轻量备选：`zonneplan/laravel-module-loader`

- PHP ^8.4 + Laravel ^12/^13，2026-11 仍在发版；
- 无 composer 插件依赖、目录扫描加载模块、路由 fail-closed 设计（模块路由加载失败即报错，适合 API 后端）；
- 但 24 stars、文档少、单一公司维护——**不建议作为核心架构依赖**。

### 4.4 评估框架与最终建议

用本项目的四个硬约束给三个活跃候选打分（✅ 帮上忙 / ➖ 无关 / ❌ 增加摩擦）：

| 约束 | nwidart | internachi/modular | zonneplan |
| --- | --- | --- | --- |
| 多数据库（一模块一连接） | ➖ | ➖ | ➖ |
| 多商户隔离 | ➖ | ➖ | ➖ |
| API-only（无前端噪音） | ❌（模块骨架带前端文件，需裁剪） | ✅ | ✅ |
| 与 AI 工具链协同（规则/技能重写量、autoload 摩擦） | ❌（全套重写 + dump-autoload） | ⚠️（规则小幅改写 + 每模块 composer update） | ⚠️（规则改写 + 生态风险） |

**结论与建议：**

1. **没有一个库能替代本项目规则/技能承担的多数据库与多商户约定**——这是业务架构问题，任何模块库都不管；引入任何候选，这部分工作量不变。
2. **现阶段维持自研约定方案**（0 个模块、刚定型、AI 工具链已就绪，是投入产出比最优解）。真实痛点"脚手架非确定性"可以用**更轻的方式**解决：借鉴 nwidart/internachi 的做法，写一个项目级 artisan 命令（如 `module:make <Name>`）直接输出 create-module 技能里的模板——确定性生成、零外部依赖、不重写任何规则。
3. **出现以下信号时再重新评估换库**：
   - 需要模块可插拔/启停、或要接入第三方开发的模块（→ nwidart）；
   - 团队扩大且多数人不走 AI 工作流，需要官方文档背书（→ internachi/modular，组织向）；
   - 模块数量多到手工维护 provider 清单/迁移命令成为负担（→ 两者皆可，按上一条分流）。

---

## 附：本次调研的实测命令

```sh
composer show -a nwidart/laravel-modules            # 版本列表、依赖约束（v13.6.0）
composer show -a nwidart/laravel-modules v13.6.0    # 单版本：laravel/framework ^13.0（dev/testbench 11）
composer show -a internachi/modular zonneplan/laravel-module-loader ...  # 备选库元数据
curl https://repo.packagist.org/p2/<pkg>.json       # 发布时间与 require 明细
curl https://api.github.com/repos/nWidart/laravel-modules   # star / 最近 push / 是否归档
php -r 'var_dump(extension_loaded("dom"), extension_loaded("simplexml"));'  # 扩展核验
grep -n 'loadMigrationsFrom' vendor/laravel/framework/src/Illuminate/Support/ServiceProvider.php  # =277
```

> 参考文档：nwidart 官方文档 <https://nwidart.github.io/laravel-modules/>；internachi/modular 的 README（含其官方对 nwidart 的对比立场）；Laravel 13 官方 providers/packages 文档（确认框架核心无模块系统、`bootstrap/providers.php` 为注册点、`make:provider` 自动写入注册清单）。
