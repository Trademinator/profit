<?php

declare(strict_types=1);

namespace Trademinator\Profit\Exception;

final class InvalidInput extends ProfitException
{
    public function __construct(string $message)
    {
        parent::__construct('invalid_input', $message);
    }
}
