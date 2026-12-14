<?php

namespace App\Exceptions;

/**
 * 出库任务尚未满足发货前置条件（未复核、明细不一致、其他任务未完成等）。
 *
 * 与执行期库存/单据失败区分：前置条件失败不改变任务状态，也不生成人工异常条目。
 */
class OutboundShipNotReadyException extends BusinessRuleException {}
