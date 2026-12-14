<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 受限声明式策略运行期失败（复杂度/耗时预算、候选非法或输出非法）。
 * 由调用方回退安全默认，不能被当成业务成功结果。
 */
class StrategyRuntimeException extends RuntimeException {}
