# 审计架构与开发约束

> 本文是实现与评审的技术参考。正式生产行为以 [`2.2.1`](../../CHANGELOG.md#221) 为基线；后续新增能力必须先在 [CHANGELOG](../../CHANGELOG.md) 的 Unreleased 区域声明。

## 架构原则

- 展示查询只读本地 SeAT/插件表，不能在 HTTP 页面中变成扫描、ESI 调用或 token 验证；
- 后台扫描通过 `DB::table()`、批量预加载与 chunk 避免 N+1；
- 审计写入与 cursor 推进必须处于同一事务；
- 重试、overlap 与镜像来源依赖唯一来源键安全幂等；
- 快照记录表达审计发生时的事实；当前 affiliation 只能补充当前展示，不能篡改历史快照。

## 审计类型与来源

| 审计类型 | 主要来源 | 范围 |
| --- | --- | --- |
| `wallet_transactions` | `character_wallet_transactions` | 旧 1.0：角色卖出监控物品。 |
| `contracts` | `contract_details`、`contract_items` | 旧 1.0：完成的 item exchange / auction 监控物品合同。 |
| `isk_donations` | `character_wallet_journals` | 固定军团成员与外部方的 `player_donation`。 |
| `member_contracts` | `character_contracts`、`contract_details`、`contract_items` | 固定军团成员与外部方的低价完成合同。 |

名称补全可使用 `character_infos`、`character_affiliations`、`corporation_infos`、`universe_names` 与 SDE `invTypes`。`character_contracts` 仅用于发现成员相关合同和 cursor，不能替代 `contract_details` 的合同业务字段。

## 旧 1.0 审计

### 钱包交易

- 以 `seat_audit_status.last_id` 增量读取，按 500 条 chunk 处理；
- 先检查角色白名单，再判定 `is_buy === 0` 与监控 `type_id`；
- 对手方固定为市场，无角色 ID；
- 写入违规快照并在完成后推进水位线。

### 监控物品合同

- 使用 `seat_audit_status.last_completed_at`；初始基线和临时回扫由迁移/命令管理；
- 仅处理 `finished` 的 `item_exchange` / `auction`；
- 在一个合同内按 `(contract_id, type_id)` 聚合监控物品；
- 角色白名单为任一方命中即豁免；军团白名单为双方都命中才豁免；
- `--since` 是旧合同临时回扫，不能推进正式水位线。

旧违规页面的查询层软过滤是旧 1.0 专用逻辑：钱包只判断发起方角色白名单；合同判断双方角色白名单或双方军团白名单。不得复用于军团审计 2.0。

## 军团审计 2.0

军团审计仅审扫描时当前成员名册与外部方之间的事件。成员 XOR 成立才记录：成员到外部为 `outbound`，外部到成员为 `inbound`；内部和纯外部事件跳过。

- **Donation**：仅处理 `player_donation`；方向由 `first_party_id → second_party_id` 确定，正负镜像 journal 必须归并；
- **成员低价合同**：只处理完成的 `item_exchange` / `auction`；低价阈值使用数据库 decimal 投影，避免 PHP float 精度误判；每份合同最多一条审计记录，完整物品列表放入 `details.items`；
- 两类扫描各自使用 `seat_audit_scan_cursors`。`audit_from` 仅约束首次读取范围，正常扫描允许有限 overlap，但正式 cursor 不得倒退；
- 白名单只对外部方应用。Unknown 外部实体不能自动被豁免。

### 捐款的增量窗口与续跑

`DonationJournalScanner` 以 `audit_from` 与已提交游标时间的较晚值为下界。按日期查找严格晚于下界的第 500 条捐款流水，使用其所在秒作为上界；不足时读取剩余范围。上下界所在秒完整入选。候选 ID 去重后，按 ID 重新关联**不带日期限制**的捐款流水，并以 `(MIN(date), MIN(character_id), id)` 严格排序和续读，保留原有异常镜像判定。只有旧镜像的窗口需继续前探，不能提前宣告成功。

每次异步执行读取当前成员、白名单和受审配置，锁住对应 cursor 后读取一批。快照写入和 cursor 推进在同一事务提交；然后才累计页面进度、释放任务等待下一批。`release()` 复用原任务及其截止时间，以数据库游标而非队列载荷保存进度。命令行仍在一个进程中按批独立提交。未改变历史补扫策略。

### 合同来源与待复查线索

- 监控物品审计按 `(date_completed, contract_id)` 续页，每轮重看水位所在秒；正式水位只前进。`--since` 严格晚于给定时间，独立于水位及待查表。金额仍按 `max(price, reward)`，同合同同物品的多行数量合并。
- 成员低价审计仍要求 `audit_from` 以来的角色映射，按最新映射时间和有效完成时间中较晚的时间、合同 ID 排序；十分钟回看只影响本轮读取。扫描中发现未完成的交换或拍卖时保存 `status` 线索，即使后续映射时间不变、完成时间又早于新游标，也能按 ID 复查。成员资格、价格和外部方白名单以实际审计时为准。
- 待查表主键为 `(scanner, contract_id)`。两条路径分别保存、复查，不相互消费。每次常规扫描先按 ID 分页取上一轮线索，再处理增量。正体积无物品或最新物品写入未超过两分钟时记为 `items`。检查全部物品行而非仅监控物品。零体积无物品不会卡住。源表没有完整写入标志，缓冲只降低部分写入风险，不能检测已长期停滞的残缺物品批次。
- 复查不推进主游标。待查变更、快照与当批常规水位同事务提交。取消、删除等终态不写审计结果。保留已有来源键，不改写历史快照。插件不会主动同步缺失的 ESI 数据。

## 审计快照、cursor 与幂等

插件表以 `seat_audit_` 为前缀。核心表包括监控物品、角色/军团白名单、旧扫描状态、受审军团配置、军团扫描 cursor 与共用违规快照。

`seat_audit_violations` 记录角色、金额、发生时间、详情和来源。军团审计可没有顶层物品；不得伪造物品数据。军团记录使用 `source_event_key`、`source_reference`、成员/外部方、方向和双方军团快照字段。来源键是唯一索引的幂等边界：重复事件必须安全忽略，不能靠页面 Cache 或先查后写保证正确性。

## 令牌审查

令牌审查是独立的只读投影，完整安全契约见 [token-audit-security.md](../token-audit-security.md)。开发时必须遵守字段最小化：`refresh_tokens` 只能读取 `character_id`、`user_id`、`deleted_at`，禁止 token、scope、JWT、`expires_on` 与内部用户标识泄漏。

## Unknown 实体解析

解析任务先通过 `/universe/names/` 分类 Unknown ID，再仅对确认角色调用 affiliation 接口。它写本地名称/affiliation 缓存，不应改写历史军团快照。页面触发必须异步；HTTP 请求中不得直接调用 ESI。

`2.2.0` 的军团审计包含九列方向映射、成员合同物品摘要及扩展 Unknown 解析范围。页面与 CSV 必须共用相同的方向、快照和筛选语义。

## 插件实现约定

- ServiceProvider 继承 `AbstractSeatPlugin`；模型继承 `ExtensibleModel`；
- 权限 scope 为 `seat-audit-monitor`，包含 `view` 与 `admin`；
- 使用 `mergeConfigFrom()` 合并侧边栏配置；
- Laravel 10 中不可使用 `dispatch_now()`；
- 对新数据源、表字段或 SeAT 依赖升级，应先执行 schema/索引 preflight，再修改查询或扫描逻辑。

## 物品名称（2.2.3）

`ItemNames` 按请求探测可选表 `crypta_tech_seat_translations`，只匹配 `invTypes`、`zh-CN` 和数值类型 ID。旧审计展示列回退到原有 `item_name`，成员合同取当前英文 SDE。数据只读，插件不依赖 Fitting 的 PHP 类。中英文关键词条件在原有权限、日期和白名单条件之内。成员合同通过 `JSON_TABLE` 从 `details.items` 取 ID，以 `EXISTS` 匹配，要求 MariaDB 10.6+ 或支持该函数的 MySQL 8.0；同一份合同不会因多个物品命中重复出现。
