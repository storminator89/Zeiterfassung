<?php

namespace App\LegacyDatabase;

use App\Chrono\ContractAccountSchema;
use App\Chrono\ContractBalanceSchema;
use App\Vacation\PlanningSchema;
use App\Vacation\VacationSchema;
use Closure;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\SQLiteConnection;
use PDO;
use Pdo\Sqlite;
use RuntimeException;
use Throwable;

/** Explicit stopped handoff for the additive planning and contract schemas. */
final class VacationPlanningV8Upgrade
{
    private readonly VacationWorkflowV7References|VacationPlanningV8References $before;
    private readonly VacationPlanningV8References $after;

    public function __construct(private readonly array $mapping, private readonly int $targetVersion = 8)
    {
        $this->before = $targetVersion === 8 ? VacationWorkflowV7References::build($mapping)
            : VacationPlanningV8References::build($mapping, $targetVersion - 1);
        $this->after = VacationPlanningV8References::build($mapping, $targetVersion);
    }

    /** Exact source or target, including the complete framework ledger. */
    public function inspect(PDO $pdo): array
    {
        $versions = $pdo->query('SELECT version FROM app_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        $version = $versions === self::versions($this->targetVersion) ? $this->targetVersion : $this->targetVersion - 1;
        if ($versions !== self::versions($version)) {
            throw new RuntimeException('The selected upgrade requires its exact source or target profile.');
        }
        $reference = $version === $this->targetVersion ? $this->after : $this->before;
        $checked = $reference->inspect($pdo);
        $expected = self::ledger($version, $reference->signatures());
        $signature = $reference->signatures()['schema_signature'];
        $profile = self::profile($version);
        if ($checked['schema_signature']!==$signature
            || $pdo->query('SELECT id,migration,batch FROM framework_migrations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)!==$expected
            || $pdo->query("SELECT seq FROM sqlite_sequence WHERE name='framework_migrations'")->fetchColumn()!==count($expected)) {
            throw new RuntimeException('The complete canonical schema and exact migration ledger are required.');
        }
        return $checked+['profile'=>$profile,'schema_version'=>$pdo->query('PRAGMA schema_version')->fetchColumn()];
    }

    /** Every existing row, account generation, policy, login counter and sequence stays covered. */
    public function preservedSource(PDO $pdo): array
    {
        $mapping=$this->mapping;
        $mapping['tables']=array_values(array_filter($mapping['tables'],static fn(array $t):bool=>$t['name']!=='app_migrations'));
        $mapping['tables'] = [...$mapping['tables'], ...VacationSchema::tables()];
        if ($this->targetVersion >= 9) {
            $mapping['tables'] = [...$mapping['tables'], ...PlanningSchema::tables()];
        }
        if ($this->targetVersion === 10) {
            $mapping['tables'] = [...$mapping['tables'], ...ContractAccountSchema::tables()];
        }
        $source=SourceSnapshot::capture($pdo,$mapping);
        $source['intake_policy_sha256']=hash('sha256',json_encode(
            $pdo->query(RuntimeAdmission::INTAKE_POLICY_SQL)->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR));
        return $source;
    }

    /** Derive only from the same old identity/settings and canonical checked V8 lineage. */
    public function manifest(RuntimeAdmission $old,array $checked): array
    {
        if ($old->schemaProfile!==self::profile($this->targetVersion - 1)
            || $checked['profile']!==self::profile($this->targetVersion) || $old->vacationSchemaSignatures()!==$this->before->signatures()) {
            throw new RuntimeException('A confirmed same-source manifest handoff is required.');
        }
        $s=$this->after->signatures();
        return ['path'=>$old->path,'device'=>$old->device,'inode'=>$old->inode,
            'schema_version'=>$checked['schema_version'],'schema_signature'=>$s['schema_signature'],
            'foreign_keys'=>$old->foreignKeys,'journal_mode'=>$old->journalMode,'synchronous'=>$old->synchronous,
            'schema_profile'=>self::profile($this->targetVersion),'base_schema_signature'=>$s['base_schema_signature'],
            'user_audit_schema_signature'=>$s['user_audit_schema_signature'],
            'intake_policy_schema_signature'=>$s['intake_policy_schema_signature'],
            'account_lifecycle_schema_signature'=>$s['account_lifecycle_schema_signature'],
            'vacation_workflow_schema_signature'=>$s['vacation_workflow_schema_signature']]
            + array_intersect_key($s, ['vacation_planning_schema_signature' => true, 'contract_account_schema_signature' => true]);
    }

    /** Caller owns verified cold backup, operator fence and stopped-worker prerequisite. */
    public function applyConnection(SQLiteConnection $connection,?Closure $guard=null): array
    {
        $pdo=$connection->getPdo();
        $expectedName = match ($this->targetVersion) {
            8 => 'chrono_offline_vacation_v8', 9 => 'chrono_offline_contract_v9', 10 => 'chrono_offline_contract_v10',
        };
        if (!$pdo instanceof Sqlite || $pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION
            || $connection->getName()!==$expectedName
            || $connection->transactionLevel()!==0
            || $pdo->inTransaction() || $connection->getConfig('transaction_mode')!=='IMMEDIATE') {
            throw new RuntimeException('The fixed offline upgrade must own its IMMEDIATE transaction.');
        }
        $checked=$this->inspect($pdo);$guard?->__invoke($pdo);
        if ($checked['profile']===self::profile($this->targetVersion)) { return $checked+['changed'=>false]; }
        $source=$this->preservedSource($pdo);
        $connection->setReconnector(static fn()=>throw new RuntimeException('Upgrade reconnect is forbidden.'));
        try {
            $connection->beginTransaction();$this->active($connection,$pdo);
            if ($this->inspect($pdo)!==$checked || $this->preservedSource($pdo)!==$source) {
                throw new RuntimeException('The stopped source changed before the upgrade lock.');
            }
            $guard?->__invoke($pdo);
            $statements = match ($this->targetVersion) {
                8 => PlanningSchema::createStatements(), 9 => ContractAccountSchema::createStatements(), 10 => ContractBalanceSchema::createStatements(),
            };
            foreach ($statements as $sql) { $pdo->exec($sql); }
            $migration = $pdo->prepare('INSERT INTO app_migrations(version) VALUES(?)');
            $migration->execute([$this->targetVersion]);
            $migration->closeCursor();
            $name=$connection->getName();
            $repository=new DatabaseMigrationRepository(new ConnectionResolver([$name=>$connection]),V2Preflight::LEDGER);
            $repository->setSource($name);
            $row=self::ledger($this->targetVersion, $this->after->signatures());
            $last=end($row);
            $repository->log($last['migration'],$last['batch']);
            $post=$this->inspect($pdo);
            if ($post['profile']!==self::profile($this->targetVersion) || $this->preservedSource($pdo)!==$source) {
                throw new RuntimeException('The additive upgrade did not preserve the existing source.');
            }
            $guard?->__invoke($pdo);$this->active($connection,$pdo);$connection->commit();
            if ($connection->getRawPdo()!==$pdo || $connection->transactionLevel()!==0 || $pdo->inTransaction()) {
                throw new RuntimeException('Upgrade commit outcome requires private offline inspection.');
            }
            return $post+['changed'=>true];
        } catch (Throwable) {
            try {
                if ($connection->getRawPdo()===$pdo && $connection->transactionLevel()>0) { $connection->rollBack(0); }
                elseif ($pdo->inTransaction()) { $pdo->rollBack(); }
                if ($pdo->inTransaction() || $connection->transactionLevel()!==0) { throw new RuntimeException; }
            } catch (Throwable) { throw new RuntimeException('Upgrade outcome is uncertain. Keep workers stopped; inspect before explicit resume.'); }
            throw new RuntimeException('Vacation upgrade not confirmed. Keep workers stopped and retain the private upgrade record.');
        }
    }

    private static function profile(int $version): string
    {
        return match ($version) {
            7 => VacationSchema::PROFILE, 8 => PlanningSchema::PROFILE, 9 => ContractAccountSchema::PROFILE, 10 => ContractBalanceSchema::PROFILE,
        };
    }

    private static function versions(int $version): array
    {
        return match ($version) {
            7 => VacationSchema::VERSIONS, 8 => PlanningSchema::VERSIONS,
            9 => ContractAccountSchema::VERSIONS, 10 => ContractBalanceSchema::VERSIONS,
        };
    }

    private static function ledger(int $version, array $signatures): array
    {
        $signatures = array_values($signatures);
        return match ($version) {
            7 => RuntimeAdmission::vacationWorkflowV7LedgerRows(...$signatures),
            8 => RuntimeAdmission::vacationPlanningV8LedgerRows(...$signatures),
            9 => RuntimeAdmission::contractAccountV9LedgerRows(...$signatures),
            10 => RuntimeAdmission::contractBalanceV10LedgerRows(...$signatures),
        };
    }

    private function active(SQLiteConnection $connection,PDO $pdo): void
    {
        if ($connection->getRawPdo()!==$pdo || $connection->transactionLevel()!==1 || !$pdo->inTransaction()) {
            throw new RuntimeException('The one captured upgrade transaction changed.');
        }
    }
}
