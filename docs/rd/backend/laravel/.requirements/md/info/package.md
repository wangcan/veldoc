# 需求1 处理结果：当前项目安装的包清单

> 日期：2026-12-02
> 需求来源：`.requirements/info/intro.txt` 需求1
> 数据来源：`composer show --direct`、`composer.json`、`package.json`、`vendor/bin/`（均为实际安装状态）

## 一、运行环境概览

| 项 | 值 |
| --- | --- |
| PHP | 8.4.16（CLI） |
| Laravel Framework | 13.44.1 |
| Composer 已安装包总数 | 115 个（含传递依赖，`composer show` 统计） |
| 前端 npm 依赖 | 已在 `package.json` 声明，**尚未安装**（无 `node_modules/`） |
| 项目形态 | API-only 后端（多模块、多商户、多数据库） |

## 二、Composer 生产依赖（require）

| 包 | 已装版本 | 约束 | 用途 |
| --- | --- | --- | --- |
| `php` | 8.4.16 | `^8.3` | 运行时 |
| `laravel/framework` | 13.44.1 | `^13.17` | 框架核心 |
| `laravel/tinker` | 3.2.0 | `^3.0` | REPL 交互式调试 |

## 三、Composer 开发依赖（require-dev）

| 包 | 已装版本 | 用途 |
| --- | --- | --- |
| `laravel/pint` | 1.32.3 | 代码格式化（项目规则：改动 PHP 后必须执行） |
| `phpunit/phpunit` | 12.5.45 | 单元/功能测试框架 |
| `mockery/mockery` | 1.6.15 | 测试 mock 对象 |
| `fakerphp/faker` | 1.24.1 | 模型工厂假数据 |
| `nunomaduro/collision` | 8.9.6 | CLI 错误堆栈美化 |
| `laravel/pail` | 1.3.0 | CLI 实时查看应用日志 |
| `laravel/pao` | 1.1.6 | PHP 测试工具的 agent 优化输出（配合 AI 工具读测试结果） |
| `laravel/boost` | 2.10.4 | Laravel Boost：AI 编程加速器（MCP 服务器 + 准则/技能同步），本项目 `CLAUDE.md` 与 `.claude/skills/` 由其生成，详见 `.requirements/md/ai/intro-boost.md` |

## 四、前端 npm 依赖（package.json）

> 本项目为 API-only 后端，前端资产仅默认欢迎页使用，因此**依赖已声明但未安装**。
> 涉及前端改动时执行 `npm install && npm run build`。

| 包 | 声明约束 | 类型 | 用途 |
| --- | --- | --- | --- |
| `vite` | `^8.0.0` | devDependencies | 前端构建工具 |
| `laravel-vite-plugin` | `^3.1` | devDependencies | Laravel 与 Vite 集成 |
| `tailwindcss` | `^4.0.0` | devDependencies | CSS 工具类框架 |
| `@tailwindcss/vite` | `^4.0.0` | devDependencies | Tailwind 的 Vite 插件 |
| `concurrently` | `^10.0.3` | devDependencies | 并行运行多个命令（`dev` 脚本用） |
| `@laravel/multiplex` | `^0.4.1` | optionalDependencies | 可选：多路复用开发服务器 |

## 五、vendor/bin 可执行工具

| 工具 | 用途 |
| --- | --- |
| `pint` | 代码格式化（`vendor/bin/pint --dirty --format agent`） |
| `phpunit` | 直接调用测试运行器（接受文件路径 / `--filter` 参数） |
| `psysh` | tinker REPL 底层 |
| `var-dump-server` | 调试转储服务器（`dump()` 收集） |

其余（`carbon`、`php-parse`、`patch-type-declarations`、`yaml-lint`）为依赖包自带的可执行文件，日常不直接使用。

## 六、包的查看与维护命令

```sh
composer show --direct            # 直接依赖及已装版本
composer show                     # 全部 115 个包（含传递依赖）
composer show laravel/framework   # 单个包详情（版本、依赖来源）
composer outdated                 # 可升级的包
npm ls --depth=0                  # 前端依赖安装状态
npm outdated                      # 前端可升级项（需先 npm install）
php artisan about                 # 环境概览（框架、PHP、驱动等）
```
