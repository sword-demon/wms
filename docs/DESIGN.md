# WMS 设计

管理仓库内商品的收发、存放与盘点，保证库存余额与实际存放一致、每一次变动可追溯。术语见 [GLOSSARY.md](../GLOSSARY.md)，决策背景见 [docs/adr/](adr/)。

## 1. 范围与阶段

**第一阶段**：基础数据、库存余额与流水、入库单、出库单、移库单、调拨单、报表、角色权限与仓库授权、期初库存导入。

**第二阶段（已完成）**：盘点管理、审计日志、系统参数。

角色权限与仓库授权提前到第一阶段：否则第一阶段的单据操作没有权限约束，返工成本高。

## 2. 数据模型

### 基础数据

| 表 | 关键字段 | 约束 |
| --- | --- | --- |
| `warehouses` | code, name, is_active | code 唯一 |
| `zones` | warehouse_id, code, name, is_active | (warehouse_id, code) 唯一 |
| `locations` | warehouse_id, zone_id, code, is_active | (warehouse_id, code) 唯一；编码如 `A-01-02` |
| `item_categories` | name, is_active | 单层，不嵌套 |
| `items` | sku, name, category_id, barcode, unit, is_expiry_managed, is_active | sku 唯一；barcode 可空唯一 |
| `partners` | code, name, type, is_active | code 唯一；type ∈ 供应商/客户/部门/其他 |
| `lots` | item_id, lot_no, production_date, expiry_date | (item_id, lot_no) 唯一 |

基础数据只停用、不物理删除，历史单据才能完整回溯。

### 库存

| 表 | 关键字段 | 说明 |
| --- | --- | --- |
| `stock_balances` | warehouse_id, location_id, item_id, lot_id, quantity `DECIMAL(15,3)` | 四元组唯一；扣减时 `SELECT … FOR UPDATE` |
| `stock_transactions` | 仓库/库位/商品/批次, quantity_before, quantity_change, quantity_after, document_id, document_line_id, operator_id, created_at | 只追加，不改不删 |

### 单据

四类单据共用两张表，状态机、编号、审核、作废、流水引用因此统一。

`documents`：doc_no（唯一）、doc_type（inbound / outbound / move / transfer / stocktake）、biz_type、warehouse_id、target_warehouse_id（调拨目标仓）、partner_id、status、source_document_id、is_opening、is_blind（盲盘）、scope_type + scope_payload + moved_from + moved_to（盘点范围）、remark、created_by、approved_by、approved_at、voided_by、voided_at。

`document_lines`：document_id、item_id、lot_id、location_id、to_location_id（移库目标库位）、quantity、snapshot_quantity（盘点快照）、counted_quantity（实盘）、remark。同一单据内同一商品可出现多行。

盘点范围 `scope_type` 取值：`warehouse`（全仓）、`zone`（`scope_payload.zone_ids`）、`location`（`location_ids`）、`item`（`item_ids`）、`moved`（动碰，用 `moved_from` / `moved_to` 按流水筛四元组）。范围在创建时确定并立即抓快照，之后不可修改。

### 系统管理

`roles`（含 `is_super`）、`role_permission`（role_id + permission_code）、`users`（增加 role_id、is_active）、`user_warehouse`（用户 ↔ 仓库）、`audit_logs`（user_id, action, target_type, target_id, payload, ip, created_at；只追加）、`system_params`（key, value）、`sequences`（单据流水号）。

权限码清单写在代码里，`role_permission` 只存权限码字符串，避免清单在数据库里漂移。系统参数的类型、默认值与取值范围同样写在代码里（`App\Support\SystemParams`），数据库只存 key/value，未落库的参数回落到默认值。

审计日志覆盖全部写操作与登录登出（含登录失败），在操作成功之后写入；payload 里的口令、令牌类字段一律脱敏。

## 3. 状态机与库存规则

- **普通单据**：`draft → approved → voided`，不可逆；已审核不能退回草稿。
- **盘点单**：`draft → counting → approved`；创建即抓快照，录入实盘数量后进入录入中，全部录入完成才能审核。审核后按差异生成"其他入库单"（盘盈）或"其他出库单"（盘亏）并自动生效，差异为 0 的行不生成单据。草稿可以作废（不影响库存）；已审核的盘点单不允许作废，要撤销就作废它生成的单据。盘点期间库存被其它单据扣减导致盘亏出库库存不足时，整单审核失败并提示重新录入实盘数量。
- **盲盘**：盘点单可选 `is_blind`，默认值取系统参数 `stocktake_default_blind`。盲盘单在审核前，单据详情与盘点报表接口都不返回快照数量与差异（页面同样不显示），录入人无法绕过页面拿到系统数量；审核通过后这些值才对外可见。
- **库存变动的唯一入口**：所有余额变动必须经同一个服务方法（事务 + 行锁 + 改余额 + 写流水）。入库、出库、移库、盘点生成的单据与作废冲回都调用它，其它地方禁止直接改 `stock_balances`。
- **禁止负库存**：出库审核时余额不足则整单失败。
- **调拨**：调拨单审核后生成调拨出库单与调拨入库单，各自审核；中间为在途状态。
- **单据编号**：类型前缀 + 日期 + 4 位流水，前缀 `IN` / `OUT` / `MV` / `TR` / `PD`，流水按前缀 + 日期重置。
- **时区**：统一 `Asia/Shanghai`，存储与展示都用它。

## 4. 权限

权限码按"模块.资源.动作"命名；角色是权限码的子集；用户单角色 + 多仓授权；超级管理员内置、不可修改删除、绕过仓库授权。接口中间件按权限码拦截，仓库授权在查询与写入层过滤；禁用用户同时撤销其全部令牌。

```
基础数据  basic.warehouse.{view,create,update,disable}
          basic.location.{view,create,update,disable}
          basic.item.{view,create,update,disable,import}
          basic.category.{view,create,update,disable}
          basic.partner.{view,create,update,disable}
入库      inbound.order.{view,create,update,approve,void}
出库      outbound.order.{view,create,update,approve,void}
库存      stock.balance.view
          stock.ledger.view
          stock.move.{view,create,update,approve,void}
          stock.transfer.{view,create,approve,void}
          stock.opening.import
盘点      stocktake.order.{view,create,update,approve,void}
报表      report.{balance,inbound,outbound,stocktake}.view
系统      system.user.{view,create,update,disable,reset-password}
          system.role.{view,create,update}
          system.audit.view
          system.param.manage
```

## 5. 接口

前缀 `/api/v1`，沿用统一响应结构 `{success, message, data}`，列表返回分页 meta。

- 基础数据：`/warehouses`、`/zones`、`/locations`、`/items`、`/item-categories`、`/partners`（增删改查 + 停用）；`POST /items/import`、`POST /locations/import`
- 库存：`GET /stock/balances`、`GET /stock/ledger`、`GET /stock/outbound-suggestions`、`POST /stock/opening-import`
- 单据：`GET|POST /documents`、`GET|PUT /documents/{id}`、`POST /documents/{id}/approve`、`POST /documents/{id}/void`
- 盘点：`POST /stocktakes`、`PUT /stocktakes/{id}/counts`、`POST /stocktakes/{id}/approve`；列表与详情复用 `/documents?doc_type=stocktake`，草稿作废复用 `POST /documents/{id}/void`
- 调拨：`POST /transfers`、`POST /transfers/{id}/approve`
- 报表：`GET /reports/{balance,inbound,outbound,stocktake}`，支持 `?export=csv`
- 系统：`/users`、`/roles`、`/audit-logs`（只读查询）、`/params`（读取对所有登录用户开放，修改需要 `system.param.manage`）

## 6. 前端

菜单六组：基础数据（仓库 / 库区 / 库位 / 商品 / 分类 / 往来单位）、入库管理、出库管理、库存管理（余额 / 流水 / 移库 / 调拨 / 期初导入 / 报表）、盘点管理、系统管理（用户 / 角色 / 审计 / 参数）。

单据用"列表 + 独立详情页"，按钮按权限码显隐。报表作为库存管理的子菜单，不新增菜单组。

## 7. 环境

本地开发用 docker-compose 编排 MySQL 8 与 Redis 7，PHP 与前端跑在宿主机。`.env` 连接本机 MySQL 与 Redis，测试继续使用 SQLite 内存库。

## 8. 测试

重点覆盖：审核写库存与流水、作废冲回、禁止负库存、并发扣减不超发、调拨在途、盘点差异生成单据、权限与仓库授权拦截、导入校验。

## 9. 第一阶段不做

金额与成本、序列号、货主、预留与冻结、收货上架与拣货复核多步、附件、站内通知、单据打印、自定义报表引擎、多语言、Excel 更新导入、PDA 与扫码。
