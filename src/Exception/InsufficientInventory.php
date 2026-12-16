<?php

declare(strict_types=1);

namespace Trademinator\Profit\Exception;

final class InsufficientInventory extends ProfitException
{
    public function __construct()
    {
        parent::__construct('insufficient_inventory', 'Requested base debit exceeds available inventory.');
    }
}
