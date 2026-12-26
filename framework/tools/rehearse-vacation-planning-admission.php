<?php

/** CLI regression for synthetic canonical V7 and V8 stores. No existing paths are accepted. */
use App\Accounts\AccountLifecycleAuthority;
use App\Accounts\IntakePolicyStore;
use App\Api\ExistingApiKeyAdmission;
use App\Auth\LegacyUser;
use App\Ldap\LdapSyncFileSources;
use App\LegacyDatabase\AuditContext;
use App\LegacyDatabase\AuditFunctions;
use App\LegacyDatabase\OfflineFiles;
use App\LegacyDatabase\RuntimeAdmission;
use App\LegacyDatabase\RuntimeDatabase;
use App\LegacyDatabase\RuntimeSchemaReference;
use App\LegacyDatabase\V2Preflight;
use App\LegacyDatabase\VacationPlanningV8References;
use App\LegacyDatabase\VacationWorkflowV7References;
use App\Setup\FreshLdapEncryptionKeyFiles;
use App\Vacation\PlanningSchema;
use App\Vacation\VacationSchema;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Connectors\SQLiteConnector;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\SQLiteConnection;

require dirname(__DIR__).'/vendor/autoload.php';

function planning_admission_expect(bool $condition, string $test): void
{
    if (!$condition) { throw new RuntimeException($test); }
    echo "PASS $test\n";
}

function planning_admission_refuses(Closure $operation): bool
{
    try { $operation(); } catch (RuntimeException|LogicException) { return true; }
    return false;
}

if (PHP_SAPI !== 'cli' || $argc !== 2 || $argv[1] !== '--disposable-new'
    || !function_exists('posix_geteuid') || posix_geteuid() === 0) {
    throw new RuntimeException('Run explicitly with --disposable-new as a non-root user.');
}

$root = dirname(__DIR__, 2);
$mapping = json_decode(file_get_contents($root.'/docs/framework/schema-map.json'), true, 512, JSON_THROW_ON_ERROR);
$v7 = VacationWorkflowV7References::build($mapping);
$v8 = VacationPlanningV8References::build($mapping);
planning_admission_expect($v8->signatures()['vacation_workflow_schema_signature'] === $v7->signatures()['schema_signature']
    && $v8->signatures()['schema_signature'] !== $v7->signatures()['schema_signature'], 'Distinct V8 leaf and unchanged canonical V7 predecessor');

$mask = umask(0077);
$directory = sys_get_temp_dir().'/chrono-fresh-'.bin2hex(random_bytes(12));
if (!mkdir($directory, 0700)) { throw new RuntimeException('Disposable private directory could not be created.'); }
$path = $directory.'/application.sqlite';
$manifestFile = $directory.'/runtime-admission.json';
$fence = $directory.'/vacation-v8-upgrade.json';
try {
    $build = require $root.'/framework/database/fixtures/vacation_workflow_v7.php';
    $memory = (new SQLiteConnector)->connect(['database' => ':memory:', 'busy_timeout' => 5000]);
    $build($memory, $mapping);
    $name = 'chrono_planning_test';
    $sqlite = new SQLiteConnection($memory, ':memory:', '', ['name' => $name]);
    $ledger = new DatabaseMigrationRepository(new ConnectionResolver([$name => $sqlite]), V2Preflight::LEDGER);
    $ledger->setSource($name);
    $ledger->createRepository();
    foreach (RuntimeAdmission::vacationWorkflowV7LedgerRows(...array_values($v7->signatures())) as $row) {
        $ledger->log($row['migration'], $row['batch']);
    }
    planning_admission_expect(planning_admission_refuses(fn () => $v8->inspect($memory)), 'Canonical V8 refuses a complete V7 store');
    foreach (PlanningSchema::createStatements() as $sql) { $memory->exec($sql); }
    $memory->exec('INSERT INTO app_migrations(version) VALUES(8)');
    $rows = RuntimeAdmission::vacationPlanningV8LedgerRows(...array_values($v8->signatures()));
    $ledger->log($rows[5]['migration'], $rows[5]['batch']);
    planning_admission_expect(planning_admission_refuses(fn () => $v7->inspect($memory)), 'Canonical V7 refuses a complete V8 store');

    $memory->exec('VACUUM INTO '.$memory->quote($path));
    chmod($path, 0600);
    $pdo = (new SQLiteConnector)->connect(['database' => $path, 'busy_timeout' => 5000]);
    $pdo->createFunction('audit_actor', static fn (): string => 'fixture', 0);
    $pdo->createFunction('audit_reason', static fn (): string => 'Synthetic V8 snapshot account', 0);
    $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
    $pdo->prepare("INSERT INTO users(username,password,email,role,auth_source,account_status,auth_generation)
        VALUES('fixture-admin',?,'admin@example.invalid','admin','local','active',1)")->execute([$hash]);
    $account = $pdo->query("SELECT * FROM users WHERE username='fixture-admin'")->fetch(PDO::FETCH_ASSOC);
    $stat = lstat($path);
    $manifest = ['path' => $path, 'device' => $stat['dev'], 'inode' => $stat['ino'],
        'schema_version' => $pdo->query('PRAGMA schema_version')->fetchColumn(),
        'foreign_keys' => $pdo->query('PRAGMA foreign_keys')->fetchColumn(),
        'journal_mode' => $pdo->query('PRAGMA journal_mode')->fetchColumn(),
        'synchronous' => $pdo->query('PRAGMA synchronous')->fetchColumn(),
        'schema_profile' => PlanningSchema::PROFILE] + $v8->signatures();
    $pdo = null;
    $admission = RuntimeAdmission::fromConfiguration($manifest);
    $reference = RuntimeSchemaReference::forAdmission($admission);
    planning_admission_expect($reference === RuntimeSchemaReference::forAdmission($admission)
        && $reference->signatures() === $v8->signatures(), 'Only the canonical same-admission reference is reused');

    $other = RuntimeAdmission::fromConfiguration($manifest);
    $lifetime = WeakReference::create($other);
    planning_admission_expect($reference !== RuntimeSchemaReference::forAdmission($other), 'Independent runtime has its own reference');
    unset($other);
    gc_collect_cycles();
    planning_admission_expect($lifetime->get() === null, 'Reused reference never retains the admission');

    $reference->inspect($memory);
    $memory->beginTransaction();
    try {
        $memory->exec('CREATE TABLE unexpected_schema_change(id INTEGER PRIMARY KEY)');
        planning_admission_expect(planning_admission_refuses(fn () => $reference->inspect($memory)),
            'Reused reference still rejects changes to the observed schema');
    } finally {
        $memory->rollBack();
    }
    $reference->inspect($memory);

    $incomplete = $manifest;
    unset($incomplete['vacation_workflow_schema_signature']);
    planning_admission_expect(planning_admission_refuses(fn () => RuntimeAdmission::fromConfiguration($incomplete)), 'Incomplete V8 manifest refused');
    $older = ['schema_profile' => VacationSchema::PROFILE, 'schema_signature' => $v7->signatures()['schema_signature']] + $incomplete;
    $v7Admission = RuntimeAdmission::fromConfiguration($older);
    planning_admission_expect(count($v7Admission->expectedLedgerRows()) === 5
        && $admission->expectedLedgerRows() === $rows, 'Exact V7 and V8 ledgers remain distinct');
    $digest = ExistingApiKeyAdmission::databaseProfileDigest($admission);
    planning_admission_expect($digest === LdapSyncFileSources::databaseProfileDigest($admission)
        && $digest === FreshLdapEncryptionKeyFiles::databaseProfileDigest($admission)
        && $digest !== ExistingApiKeyAdmission::databaseProfileDigest($v7Admission), 'API and LDAP metadata agree on full V8 lineage');

    file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
    $runtime = new RuntimeDatabase($admission, new OfflineFiles([$root]));
    $read = $runtime->readConnection($admission->configuration(), 'chrono');
    $policy = $read->transaction(fn () => (new IntakePolicyStore($admission))->readForAccountAuthority($read->getPdo(), true));
    planning_admission_expect($runtime->isVacationWorkflowV7() && $runtime->isVacationPlanningV8()
        && $policy->revision === 1, 'Real V8 PDO reader and generation-bound intake policy');
    $read->disconnect();
    $audit = new AuditContext();
    $writer = $runtime->writer($audit, new AuditFunctions(static fn (): AuditContext => $audit));
    planning_admission_expect(!$writer->consumeLoginBudget('fixture-admin', '192.0.2.1'), 'Real V8 IMMEDIATE login-budget writer');
    unset($writer);
    $user = (new LegacyUser())->setRawAttributes($account);
    $snapshot = $runtime->databaseSnapshot($user, AccountLifecycleAuthority::capture($account));
    planning_admission_expect((int)$snapshot->headers()['Content-Length'] > 0, 'V8 native SQLite3 snapshot and same-schema copy');
    $snapshot->discard();

    file_put_contents($fence, "disposable pending marker\n");
    planning_admission_expect(planning_admission_refuses(fn () => $runtime->readConnection($admission->configuration(), 'chrono')),
        'V8 pending upgrade fence blocks runtime admission');
} finally {
    foreach ([$fence, $manifestFile, $path] as $file) { if (is_file($file)) { unlink($file); } }
    rmdir($directory);
    umask($mask);
}
