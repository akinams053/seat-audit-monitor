# Changelog

本项目遵循 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/) 的记录方式，并使用语义化版本的发布原则。

## [Unreleased]

暂无未发布变更。

## [2.2.3] - 2026-12-12

### Added

- 简体中文界面可选复用本地 Fitting 物品词典，覆盖监控物品、旧钱包与合同、成员合同摘要和详情、CSV。没有词典或译名时沿用原快照或英文 SDE。
- 监控管理支持按中英文选取物品。审计关键词同时查找中英文物品名，成员合同按完整快照匹配，不限于摘要。

### Changed

- 旧审计列表和导出共用查询；成员合同导出分批读取物品名。无新增迁移，不改写审计快照。

## [2.2.2] - 2026-12-12

### Fixed

- 捐款审计按日期窗口定位待处理流水，再按完整镜像分组；避免每批重新聚合全部历史捐款。
- 网页扫描每批提交后让出队列，复用同一次进度；受控中断后重新发起可从数据库断点继续。网页和命令行共用捐款启动锁。
- 两类合同审计在明细缺失或仍在写入时登记待查，下次常规扫描复查。成员低价审计同时考虑完成时间和角色关联时间，跟踪扫描时尚未成交的合同。
- 监控物品审计改用同秒按合同 ID 续页，按批提交结果和水位，仅对命中物品加载参与方。成员低价审计先过滤候选再加载完整物品快照。

### 升级要求

- 新增插件表 `seat_audit_pending_contracts`。恢复扫描前须完成插件迁移；不重置已有游标，不自动回填历史记录。

## [2.2.1] - 2026-07-25

### Fixed

- 修正 SeAT 插件元数据中的仓库 URL 为空的问题，使模块版本页可显示项目 GitHub 链接。

## [2.2.0] - 2026-07-25

### Added

- 令牌审查的最后离线显示、筛选与 CSV 列；
- 军团审计九列交易视图、成员合同物品摘要、合同详情弹窗与关键词筛选；
- 军团审计页的 Unknown 角色、实体、军团及联盟名称异步解析；
- 安装、升级、运行、用户使用、令牌安全与架构的分层文档体系。

### Changed

- 军团审计的页面和 CSV 按 `direction` 显式映射发起方与接收方，并使用审计快照军团显示历史关系；
- README 重构为生产部署入口，正式安装与升级路径统一使用受限插件 migration。

## [2.1.1] - 2026-07-23

### Fixed

- 修正令牌审查在角色级筛选后误判 SeAT 用户主角色是否属于当前军团范围的问题。

## [2.1] - 2026-07-23

### Added

- 固定军团的 ISK Donation 与成员低价合同审计；
- 军团审计页面、异步扫描进度与 CSV 导出；
- 只读令牌审查页面与 CSV 导出。

### Changed

- 扩展审计权限，使查看和管理职责分离；
- 为军团审计引入独立 cursor、幂等来源事件键与受审军团配置。

[Unreleased]: https://github.com/akinams053/seat-audit-monitor/compare/2.2.3...HEAD
[2.2.3]: https://github.com/akinams053/seat-audit-monitor/compare/2.2.2...2.2.3
[2.2.2]: https://github.com/akinams053/seat-audit-monitor/compare/2.2.1...2.2.2
[2.2.1]: https://github.com/akinams053/seat-audit-monitor/compare/2.2.0...2.2.1
[2.2.0]: https://github.com/akinams053/seat-audit-monitor/compare/2.1.1...2.2.0
[2.1.1]: https://github.com/akinams053/seat-audit-monitor/compare/2.1...2.1.1
[2.1]: https://github.com/akinams053/seat-audit-monitor/releases/tag/2.1
