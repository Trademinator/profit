<?php

declare(strict_types=1);

namespace Trademinator\Profit;

/** Identity and precision of the shared mathematical contract. */
final class Algorithm
{
    public const ID = 'strict-lifo-v1';
    public const CONTRACT_VERSION = 1;
    public const AMOUNT_SCALE = 24;
    public const COMPARISON_SCALE = 96;

    private function __construct()
    {
    }
}
