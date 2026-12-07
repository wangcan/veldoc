# 需求2 处理结果：项目管理维护常用命令

> 日期：2026-12-02
> 需求来源：`.requirements/info/intro.txt` 需求2
> 说明：命令均来自当前环境实测（`php artisan list`）与项目约定（`.claude/rules/`、`CLAUDE.md`）；
> 多模块多数据库相关的命令模式是本项目特有的，已单独标注。

## 一、开发与运行

```sh
composer run dev        # 本地开发（等价于 php artisan dev），统一编排开发进程
php artisan dev:list    # 查看 dev 编排的进程列表
php artisan serve       # 仅启动简易 HTTP 服务（不启 Vite/队列）
composer run setup      # 全新初始化：install + .env + key + migrate + 前端构建
```

## 二、测试

```sh
php artisan test                       # 全量测试（composer test 等价）
php artisan test --compact             # 紧凑输出
php artisan test tests/Feature/<Name>/ # 单模块测试（窄化优先，项目规则）
php artisan test --filter <TestName>   # 单个测试
vendor/bin/phpunit                     # 直接调用运行器，接受同样的路径/--filter 参数
php artisan make:test <Name> --feature # 建功能测试（模块测试放 tests/Feature/<Name>/）
php artisan make:test <Name> --unit    # 建单元测试
```

## 三、代码风格

```sh
vendor/bin/pint --dirty --format agent   # 仅格式化本次改动的 PHP 文件（改动后必须执行）
vendor/bin/pint                          # 格式化全部
```

## 四、数据库与迁移（多模块多库模式）

```sh
# 核心（默认连接）：常规迁移
php artisan migrate
php artisan migrate:status
php artisan migrate:rollback

# 模块库：必须显式指定连接与迁移路径，禁止依赖全局 migrate
php artisan migrate --database=mod_<name> --path=app/Modules/<Name>/database/migrations
php artisan migrate:status --database=mod_<name> --path=app/Modules/<Name>/database/migrations

# 检查与连接验证
php artisan db:show --database=mod_<name>          # 模块库概览
php artisan db:table <表名>                        # 表结构
php artisan config:show database.connections.mod_<name>   # 连接配置核对
php artisan db:seed                                # 数据填充
```

## 五、路由与状态检查

```sh
php artisan route:list --path=api     # API 路由（模块接口挂载在 api/v1/<kebab-name>）
php artisan route:list --name=orders  # 按名称过滤；另有 --method=、--except-vendor、--only-vendor
php artisan about                     # 环境概览
php artisan config:show app.name      # 读取配置（点号路径）
php artisan env                       # 当前环境
```

## 六、Tinker 与日志

```sh
php artisan tinker --execute 'User::where("active", true)->count();'   # 外层单引号防 shell 展开
php artisan pail                      # 实时滚动查看应用日志
```

## 七、缓存与维护模式

```sh
php artisan optimize:clear   # 一次清掉 config/route/view/event 等全部缓存
php artisan config:clear     # 分类清理：cache:clear / route:clear / view:clear
php artisan down             # 维护模式（API 将返回 503）
php artisan up               # 退出维护模式
php artisan key:generate     # 重新生成 APP_KEY
```

## 八、依赖管理

```sh
composer install        # 按锁文件安装
composer update         # 升级依赖（项目规则：改依赖需用户批准）
composer dump-autoload # 重建自动加载映射（新增类找不到时先执行它）
composer outdated       # 查看可升级项
npm install && npm run build   # 前端依赖与构建（仅欢迎页资产需要）
```

## 九、脚手架与模块工作流（项目特有）

```sh
# 模块内常规脚手架（均带 --no-interaction）
php artisan make:controller / make:model / make:request / make:resource
php artisan make:factory / make:seeder / make:provider / make:migration

# 新建业务模块：使用项目 skill（生成 provider、routes、migrations、数据库连接全套结构）
#   /project:make-module <Name>  或  create-module 技能

# Laravel Boost 维护（AI 编程环境）
php artisan boost:update        # 更新准则与技能
php artisan boost:index-rules   # 重建规则索引
php artisan boost:list-skills   # 查看已同步技能

php artisan docs validation     # 在浏览器打开官方文档指定页
```
