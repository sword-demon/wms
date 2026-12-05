<?php

namespace App\Exceptions;

/**
 * 库存不足：出库、移库或冲回入库时余额不够，整单失败。
 */
class InsufficientStockException extends BusinessRuleException {}
