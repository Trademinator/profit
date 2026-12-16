<?php

declare(strict_types=1);

namespace Trademinator\Profit\Exception;

abstract class ProfitException extends \RuntimeException
{
    protected function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
