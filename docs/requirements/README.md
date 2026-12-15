# WMS 作业优化与智能调度需求

本组文档从 [慕课网课程目录](../imooc-wms-agent-course-chapters.md) 提炼适用于本项目的业务能力，并以当前 Laravel WMS 为落地基线。课程中的 Java 微服务、RocketMQ、AgentScope 实现不构成本项目技术要求。

## 文档

- [总览与共同约束](./overview.md)：目标、范围、阶段、角色、Laravel 技术边界与跨能力验收标准。
- [库位推荐与库存预占](./location-recommendation-and-reservation.md)
- [入库任务聚合与分配](./inbound-task-planning.md)
- [出库波次、拣货策略与路径规划](./outbound-wave-and-picking.md)
- [拣货执行、复核与发货闭环](./picking-execution-and-shipping.md)
- [跨仓调度优化](./cross-warehouse-planning.md)
- [Agent 决策与受控执行](./agent-decision-and-execution.md)
- [声明式自定义策略](./custom-strategy-rules.md)

## 当前确认的决策

需求范围及执行边界来自本轮需求梳理；未确定的运营参数（例如租约时长、策略权重、重试次数）应由实施方案结合负载与运营规则确定，不在需求阶段伪装成已确认值。
