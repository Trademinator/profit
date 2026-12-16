<?php

declare(strict_types=1);

namespace Trademinator\Profit;

/** Identity of the P1 mathematical contract; the calculator is implemented in P2. */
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
