<?php

namespace App\LegacyDatabase;

/**
 * Canonical, anonymous predecessor databases for one schema build.
 * Both the fixture and the signature checks must use the same source mapping.
 */
final class SchemaLineage
{
    private IntakePolicyV4References $intake;
    private AccountLifecycleV5References $accounts;

    public function __construct(public readonly array $mapping) {}

    /** Direct fixture callers can still supply the original mapping array. */
    public static function from(array|self $mapping): self
    {
        return $mapping instanceof self ? $mapping : new self($mapping);
    }

    public function intake(): IntakePolicyV4References
    {
        return $this->intake ??= IntakePolicyV4References::build($this->mapping);
    }

    public function accounts(): AccountLifecycleV5References
    {
        return $this->accounts ??= AccountLifecycleV5References::fromLineage($this);
    }
}
