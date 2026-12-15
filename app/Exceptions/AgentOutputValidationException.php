<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 模型输出未通过 schema、候选合法性或最新状态校验。
 */
class AgentOutputValidationException extends RuntimeException
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }
}
