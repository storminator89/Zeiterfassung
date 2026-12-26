<?php

namespace App\LegacyDatabase;

use App\Accounts\IntakePolicy;
use PDO;
use RuntimeException;

/** Explicit canonical anonymous references only; never opens a user-supplied path. */
final class AccountLifecycleV5References
{
    private function __construct(
        private readonly array $mapping,
        private readonly V2Preflight $preflight,
        private readonly PDO $v5,
        private readonly array $signatures,
    ) {}

    /** Trusted unchanged source inventory, not request/configuration mapping. */
    public static function build(array $mapping): self
    {
        return self::fromLineage(new SchemaLineage($mapping));
    }

    /** @internal Reuse the canonical predecessor for both signature and fixture checks. */
    public static function fromLineage(SchemaLineage $lineage): self
    {
        $mapping = $lineage->mapping;
        $preflight = new V2Preflight($mapping);
        $predecessors = $lineage->intake()->signatures();
        $v5 = ReferenceDatabase::create();
        $build = require dirname(__DIR__, 2).'/database/fixtures/account_lifecycle_v5.php';
        $build($v5, $lineage);
        ReferenceDatabase::createLedger($v5);
        $signatures = [
            'base_schema_signature' => $predecessors['base_schema_signature'],
            'user_audit_schema_signature' => $predecessors['user_audit_schema_signature'],
            'intake_policy_schema_signature' => $predecessors['schema_signature'],
            'schema_signature' => $preflight->inspectAccountLifecycleV5($v5, $v5)['schema_signature'],
        ];
        RuntimeAdmission::accountLifecycleV5LedgerRows(...array_values($signatures));

        return new self($mapping, $preflight, $v5, $signatures);
    }

    public function signatures(): array
    {
        return $this->signatures;
    }

    /** Structural V5 preflight also works after legitimate account/policy changes. */
    public function inspect(PDO $target): array
    {
        return $this->preflight->inspectAccountLifecycleV5($target, $this->v5);
    }

    /** Initial registration only: exact canonical empty state, no old-data path. */
    public function requireFresh(PDO $target): array
    {
        $checked = $this->inspect($target);
        if ($checked['schema_signature'] !== $this->signatures['schema_signature']) {
            throw new RuntimeException('The canonical fresh account-lifecycle-v5 source is required.');
        }
        $mapping = $this->sourceMapping();
        if (SourceSnapshot::capture($target, $mapping) !== SourceSnapshot::capture($this->v5, $mapping)) {
            throw new RuntimeException('Existing source state cannot be registered as a fresh installation.');
        }
        if ($target->query("SELECT 1 FROM sqlite_schema WHERE type='table' AND name='login_attempts'")->fetchColumn() !== false
            && (int) $target->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn() !== 0) {
            throw new RuntimeException('A fresh source cannot contain existing login attempts.');
        }
        $policy = IntakePolicy::fromRow($target->query(RuntimeAdmission::INTAKE_POLICY_SQL)->fetch(PDO::FETCH_ASSOC));
        if (! $policy->manualEnabled || $policy->ldapSyncEnabled || $policy->registrationEnabled
            || $policy->revision !== 1 || $policy->updatedBy !== null) {
            throw new RuntimeException('The unchanged initial intake policy is required.');
        }

        return $checked;
    }

    /** NEW budget-ready producer only; generic absent/empty compatibility stays exact. */
    public function requireFreshLoginBudget(PDO $target): array
    {
        $checked = $this->requireFresh($target);
        FreshLoginBudgetTable::requireEmpty($target);

        return $checked;
    }

    /** Hash preservation evidence includes policy metadata but never returns its row. */
    public function preservedSource(PDO $target): array
    {
        $source = SourceSnapshot::capture($target, $this->sourceMapping());
        $source['policy_signature'] = hash('sha256', json_encode(
            $target->query(RuntimeAdmission::INTAKE_POLICY_SQL)->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR,
        ));

        return $source;
    }

    private function sourceMapping(): array
    {
        $mapping = $this->mapping;
        // Absent vs empty lazy table is equivalent only after exact schema
        // preflight and the explicit zero-row check above, never for live data.
        $mapping['tables'] = array_values(array_filter($mapping['tables'], static fn (array $table): bool => $table['name'] !== 'login_attempts'));

        return $mapping;
    }
}
