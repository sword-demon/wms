# WMS 仓储管理系统

面向仓库日常作业的前后端分离 WMS MVP，管理商品的收发、存放与盘点，保证**库存余额**与实际存放一致，并让每一次库存变动都可追溯。

后端提供 Laravel `/api/v1` RESTful API，前端是独立的 React 管理端。当前已覆盖基础数据、库存余额与流水、入库/出库/移库/调拨单据、期初库存导入、报表、用户与角色权限，以及盘点管理、审计日志与系统参数。

## 功能范围

| 模块 | 当前能力 |
| --- | --- |
| 基础数据 | 仓库、库区、库位、商品分类、商品、往来单位；支持停用，商品与库位支持批量导入 |
| 库存 | 库存余额、不可变库存流水、出库建议、在途库存、期初库存导入 |
| 单据 | 入库单、出库单、移库单、调拨单；草稿、审核、作废与库存冲回 |
| 报表 | 库存余额、入库、出库、盘点报表；支持 CSV 导出 |
| 系统管理 | 用户、角色与权限码、仓库授权、账号停用、密码重置、登录设备管理、审计日志、系统参数 |
| 个人中心 | 资料与密码修改；改密后撤销其他设备令牌 |
| 盘点 | 盘点单、盘点范围（仓库/库区/库位/商品/动碰）、快照与实盘录入、盲盘、差异生成出入库单 |

库存变动统一经过领域服务：事务 + 行锁 + 修改余额 + 写入流水，禁止负库存，调拨审核后在途，作废时按原流水冲回。

## 技术栈

| 层级 | 技术 |
| --- | --- |
| 后端 | PHP 8.3+、Laravel 13、Laravel Sanctum、Eloquent ORM |
| 数据库 | MySQL 8（开发与生产）；SQLite 内存库用于测试 |
| 缓存 / 队列 | Redis 7 |
| 前端 | React 19、TypeScript、Vite 8、Ant Design 6、React Router 8、Tailwind CSS 4 |
| 质量 | PHPUnit 12、PHPStan / Larastan（level 7）、Laravel Pint、TypeScript、pnpm |
| 本地中间件 | Docker Compose（MySQL 13306、Redis 16380） |

## 架构

```text
浏览器
  └─ React SPA（Vite，:5173）
       └─ /api 开发代理 → Laravel API（:8000）
            ├─ MySQL 8（:13306）
            └─ Redis 7（:16380）
```

- 开发环境由 Vite 将 `/api` 代理到 Laravel，前后端同源，避免跨域。
- 生产环境前后端可独立部署：前端构建产物由静态服务器或 Nginx 托管，Laravel 不接管 SPA 路由。
- 前后端通过 Bearer Token 认证，接口统一返回 `{success, message, data}`，列表附带分页信息。

## 目录结构

```text
app/
  Http/Controllers/Api/V1/   API 控制器
  Http/Requests/             Form Request 校验
  Http/Resources/            API Resource 输出
  Http/Middleware/           权限、账号状态中间件
  Models/                    Eloquent 模型
  Services/                  单据、库存、期初导入等领域服务
  Support/                   权限码、数量、CSV 等支撑代码
database/
  migrations/                表结构
  factories/                 测试与种子数据工厂
  seeders/                   演示数据
frontend/
  src/api/                   API 客户端与类型
  src/pages/                 业务页面
  src/components/            列表、单据、报表等复用组件
docs/
  DESIGN.md                  设计说明
  adr/                       架构决策记录
```

术语定义见 [GLOSSARY.md](GLOSSARY.md)，领域设计见 [docs/DESIGN.md](docs/DESIGN.md)。

## 本地开发

### 环境要求

- PHP 8.3+，启用 `pdo_mysql`、`redis` 等扩展
- Composer 2
- Node.js 22+，pnpm 11（推荐通过 `corepack enable` 启用）
- Docker（用于 MySQL 与 Redis）
- 可选：Laravel Herd / Valet、MySQL 与 Redis 的本地安装

### 启动步骤

```bash
docker compose up -d
composer setup
php artisan db:seed
composer dev
```

`composer setup` 会安装 PHP 与前端依赖、复制 `.env`、生成应用密钥、创建 SQLite 文件（仅 SQLite 模式需要）、执行迁移，并安装前端依赖。

启动后访问：

- 前端：http://localhost:5173
- 后端：http://localhost:8000
- 健康检查：http://localhost:8000/up

`composer dev` 会同时启动 Laravel、队列、日志与 Vite；首次运行可能通过 `npx` 拉取 `@laravel/multiplex`。也可以分开启动：

```bash
php artisan serve
composer dev:frontend
```

### 演示账号

执行 `php artisan db:seed` 后会创建：

| 账号 | 密码 | 角色 |
| --- | --- | --- |
| `admin@example.com` | `password` | 超级管理员 |
| `keeper@example.com` | `password` | 仓管员 |

演示账号仅用于本地开发，部署前必须修改或移除。

### 使用 SQLite

默认 `.env.example` 使用 MySQL。若只想快速体验，可将 `.env` 改为：

```dotenv
DB_CONNECTION=sqlite
DB_DATABASE=/absolute/path/to/database/database.sqlite
```

### 前端环境变量

前端默认值已可直接运行。需要覆盖时，将 `frontend/.env.example` 复制为 `frontend/.env.development`：

```dotenv
VITE_API_BASE_URL=/api/v1
VITE_APP_NAME=WMS 管理后台
VITE_DEV_PROXY_TARGET=http://127.0.0.1:8000
```

## API 约定

- 统一前缀：`/api/v1`
- 认证方式：`Authorization: Bearer <token>`
- 成功响应：

```json
{
  "success": true,
  "message": "登录成功",
  "data": {}
}
```

- 失败响应：`{success: false, message, errors?}`；`errors` 为字段级校验错误。
- 登录接口：`POST /api/v1/auth/login`

```bash
curl -X POST http://localhost:8000/api/v1/auth/login \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"password","device_name":"cli"}'
```

查看全部路由：

```bash
php artisan route:list --path=api --except-vendor
```

## 测试与质量

```bash
composer test          # Pint 检查 + PHPStan + PHPUnit
composer frontend:check # TypeScript 类型检查 + 前端生产构建
composer ci:check       # 前端检查 + 后端测试，CI 使用
```

单独运行后端测试：

```bash
php artisan test --compact
```

测试默认使用 SQLite 内存库，不依赖本地 MySQL。

## 生产部署

1. 后端安装依赖并构建缓存：

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize
```

2. 前端构建：

```bash
cd frontend
pnpm install --frozen-lockfile
pnpm build
```

3. 将 `frontend/dist` 交给 Nginx 或静态托管服务，并配置 SPA fallback 到 `index.html`。
4. 构建前设置 `VITE_API_BASE_URL=https://api.example.com/api/v1`，后端设置 `CORS_ALLOWED_ORIGINS=https://admin.example.com`。
5. 生产环境设置 `APP_ENV=production`、`APP_DEBUG=false`，并通过队列进程运行 `php artisan queue:work`。
6. `SANCTUM_TOKEN_EXPIRATION` 控制令牌有效期（分钟），默认 7 天。

## 相关文档

- [GLOSSARY.md](GLOSSARY.md)：业务术语
- [docs/DESIGN.md](docs/DESIGN.md)：数据模型、状态机、权限与接口设计
- [docs/adr](docs/adr)：架构决策记录
