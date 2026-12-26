<?php

namespace App\LegacyDatabase;

use App\Chrono\ContractAccountSchema;
use App\Chrono\ContractBalanceSchema;
use App\Vacation\PlanningSchema;
use PDO;
use RuntimeException;

/** Canonical additive V8 reference built off the complete and distinct V7 schema. */
final readonly class VacationPlanningV8References
{
    private function __construct(
        private V2Preflight $preflight,
        private PDO $reference,
        private array $signatures,
        private int $version,
    ) {}

    public static function build(array $mapping, int $version = 8): self
    {
        $lineage = new SchemaLineage($mapping);
        $preflight = new V2Preflight($mapping);
        $pdo = ReferenceDatabase::create();
        $createV7 = require dirname(__DIR__, 2).'/database/fixtures/vacation_workflow_v7.php';
        $createV7($pdo, $lineage);

        // The canonical signatures include the structure of the empty framework ledger
        // in preflight comparisons. Its row data never determines a schema signature.
        ReferenceDatabase::createLedger($pdo);
        $predecessors = $lineage->accounts()->signatures();
        $signatures = [
            'base_schema_signature' => $predecessors['base_schema_signature'],
            'user_audit_schema_signature' => $predecessors['user_audit_schema_signature'],
            'intake_policy_schema_signature' => $predecessors['intake_policy_schema_signature'],
            'account_lifecycle_schema_signature' => $predecessors['schema_signature'],
            'vacation_workflow_schema_signature' => $preflight->inspectVacationWorkflowV7($pdo, $pdo)['schema_signature'],
        ];

        foreach (PlanningSchema::createStatements() as $sql) { $pdo->exec($sql); }
        $pdo->exec('INSERT INTO app_migrations(version) VALUES(8)');

        $signatures['schema_signature'] = $preflight->inspectVacationPlanningV8($pdo, $pdo)['schema_signature'];
        RuntimeAdmission::vacationPlanningV8LedgerRows(...array_values($signatures));
        if ($version >= 9) {
            $signatures['vacation_planning_schema_signature'] = $signatures['schema_signature'];
            unset($signatures['schema_signature']);
            foreach (ContractAccountSchema::createStatements() as $sql) { $pdo->exec($sql); }
            $pdo->exec('INSERT INTO app_migrations(version) VALUES(9)');
            $signatures['schema_signature'] = $preflight->inspectContractAccountV9($pdo, $pdo)['schema_signature'];
            RuntimeAdmission::contractAccountV9LedgerRows(...array_values($signatures));
        }
        if ($version === 10) {
            $signatures['contract_account_schema_signature'] = $signatures['schema_signature'];
            unset($signatures['schema_signature']);
            foreach (ContractBalanceSchema::createStatements() as $sql) { $pdo->exec($sql); }
            $pdo->exec('INSERT INTO app_migrations(version) VALUES(10)');
            $signatures['schema_signature'] = $preflight->inspectContractBalanceV10($pdo, $pdo)['schema_signature'];
            RuntimeAdmission::contractBalanceV10LedgerRows(...array_values($signatures));
        }

        $pdo->exec('PRAGMA query_only=ON');

        return new self($preflight, $pdo, $signatures, $version);
    }

    /** Caller owns the complete manifest, identity check, and transaction scope. */
    public static function requireAdmitted(PDO $pdo, RuntimeAdmission $admission): void
    {
        if (!$admission->supportsVacationPlanning()
            || $pdo->query('PRAGMA schema_version')->fetchColumn() !== $admission->schemaVersion
            || $pdo->query('SELECT id,migration,batch FROM framework_migrations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) !== $admission->expectedLedgerRows()) {
            throw new RuntimeException('Exact vacation planning profile admission required.');
        }
        VacationWorkflowV7References::requireSourceConnection($pdo, $admission);
        $reference = RuntimeSchemaReference::forAdmission($admission);
        if ($reference->signatures() !== $admission->vacationSchemaSignatures()) {
            throw new RuntimeException('Canonical planning lineage required.');
        }
        $reference->inspect($pdo);
    }

    public function signatures(): array
    {
        return $this->signatures;
    }

    public function schemaInventory(): array
    {
        return $this->reference->query(VacationWorkflowV7References::SCHEMA_SQL)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function inspect(PDO $target): array
    {
        $checked = match ($this->version) {
            8 => $this->preflight->inspectVacationPlanningV8($target, $this->reference),
            9 => $this->preflight->inspectContractAccountV9($target, $this->reference),
            10 => $this->preflight->inspectContractBalanceV10($target, $this->reference),
        };
        if ($checked['schema_signature'] !== $this->signatures['schema_signature']) {
            throw new RuntimeException('Canonical planning schema required.');
        }
        return $checked;
    }
}
