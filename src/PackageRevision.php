<?php

declare(strict_types=1);

namespace Trademinator\Profit;

use Trademinator\Profit\Exception\InvalidInput;
use Trademinator\Profit\Internal\Input;

/**
 * Caller-declared provenance, validated for format only; not an execution attestation.
 * The mathematical core never reads Git, installed files or disk to verify this claim.
 */
final readonly class PackageRevision
{
    public string $version;
    public string $reference;

    public function __construct(mixed $version, mixed $reference)
    {
        $this->version = Input::identifier($version, 'package.version');
        if (!is_string($reference) || preg_match('/\A(?:[a-fA-F0-9]{40}|[a-fA-F0-9]{64})\z/', $reference) !== 1) {
            throw new InvalidInput('package.reference must be a full Git commit hash.');
        }
        $this->reference = strtolower($reference);
    }

    public function toArray(): array
    {
        return ['name' => 'trademinator/profit', 'version' => $this->version, 'reference' => $this->reference];
    }
}
