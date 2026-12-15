<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Agent 命令在执行前/执行中遇到明确拒绝（参数、状态、无候选等）。
 * 属于永久失败：不重试队列，直接记录失败并进入人工处理。
 */
class AgentCommandException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
