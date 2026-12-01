<?php

use App\Accounts\AccountLifecycleAuthority;
use App\Api\ExistingApiKeyAdmission;
use App\Chrono\ContractAccountTerms;
use App\Chrono\ContractBalanceEntries;
use App\Ldap\LdapSyncFileSources;
use App\LegacyDatabase\AuditContext;
use App\LegacyDatabase\AuditFunctions;
use App\LegacyDatabase\FreshApplicationFiles;
use App\LegacyDatabase\OfflineFiles;
use App\LegacyDatabase\RuntimeAdmission;
use App\LegacyDatabase\RuntimeDatabase;
use App\LegacyDatabase\VacationPlanningV8Upgrade;
use App\Setup\FirstAdminSetupFiles;
use App\Setup\FreshApplicationKeyFiles;
use App\Setup\FreshApiSigningKeyFiles;
use App\Setup\FreshLdapEncryptionKeyFiles;
use App\Vacation\VacationWorkflow;
use Illuminate\Hashing\BcryptHasher;

// The fixture creates its own randomly named private directory outside the checkout.
// Never run this command as root or against an existing application data directory.
if (PHP_SAPI !== 'cli' || posix_geteuid() === 0 || $argc !== 1) { exit(2); }
$root = dirname(__DIR__);
require $root.'/framework/vendor/autoload.php';
require $root.'/lib/attendance.php';
require $root.'/lib/practice.php';

function check(bool $ok, string $test): void
{
    if (!$ok) { throw new RuntimeException($test); }
    echo "PASS $test\n";
}

function artisan(string $root, string $instance, string $backup, array $extras = [], string $command = 'chrono:vacation-planning-v8'): array
{
    $process = proc_open([PHP_BINARY, $root.'/framework/artisan', $command,
        '--instance='.$instance, '--backup='.$backup, '--no-interaction', ...$extras],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root.'/framework',
        ['APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'FRAMEWORK_FRESH_WEB_ENABLED' => 'false',
            'FRAMEWORK_CHRONO_READ_ENABLED' => 'false', 'FRAMEWORK_CHRONO_WRITE_ENABLED' => 'false']);
    if (!is_resource($process)) { throw new RuntimeException('Fixture command could not start'); }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), json_decode($output ?: '', true)];
}

function manifest(string $instance): RuntimeAdmission
{
    return RuntimeAdmission::fromConfiguration(json_decode(file_get_contents($instance.'/runtime-admission.json'), true, 32, JSON_THROW_ON_ERROR));
}

function removeFixture(string $directory): void
{
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($directory);
}

$parent = sys_get_temp_dir().'/chrono-vacation-v8-test-'.bin2hex(random_bytes(12));
umask(0077);
if (!mkdir($parent, 0700)) { exit(2); }
try {
    $mapping = json_decode(file_get_contents($root.'/docs/framework/schema-map.json'), true, 512, JSON_THROW_ON_ERROR);
    $files = new OfflineFiles([$root, $root.'/framework/public']);
    $instance = FreshApplicationFiles::createNewVacationWorkflowV7($parent)['directory'];
    FreshApiSigningKeyFiles::createNew($instance);
    FreshLdapEncryptionKeyFiles::createNew($instance, [$root]);
    FreshApplicationKeyFiles::createNew($instance);
    $hasher = new BcryptHasher(['rounds' => 4]);
    FirstAdminSetupFiles::createLocalAdministrator($instance, $hasher, static fn (): array => [
        'username' => 'fixture-admin', 'email' => 'fixture-admin@example.test', 'password' => 'Fixture-only-Password-8',
        'password_confirmation' => 'Fixture-only-Password-8',
    ]);
    $dbPath = $instance.'/application.sqlite';
    $old = manifest($instance);
    $seed = new Pdo\Sqlite('sqlite:'.$dbPath);
    practice_connection($seed);
    att_exec($seed, "INSERT INTO users(username,email,password,role,regelarbeitszeit,account_status,auth_generation) VALUES('fixture-user','fixture-user@example.test',?,'user',6,'active',1)", [$hasher->make('Fixture-only-Password-7')]);
    $owner = AccountLifecycleAuthority::capture(att_one($seed, 'SELECT * FROM users WHERE username=?', ['fixture-user']));
    $admin = AccountLifecycleAuthority::capture(att_one($seed, 'SELECT * FROM users WHERE username=?', ['fixture-admin']));
    $seed = null;
    $runtime = new RuntimeDatabase($old, $files);
    $context = new AuditContext();
    $writer = $runtime->writer($context, new AuditFunctions(static fn () => $context));
    $receipt = $writer->vacationWorkflow($owner, ['action' => 'request', 'command_id' => str_repeat('a',32),
        'reason' => 'Synthetic V7 vacation request', 'start_date' => '2030-01-07', 'end_date' => '2030-01-07']);
    $read = $runtime->readConnection($old->configuration(), 'chrono');
    $preview = $read->transaction(fn () => VacationWorkflow::approvalPreviewLocked($read->getPdo(), $admin, (int) $receipt['request_id']));
    $read->disconnect();
    $read = null;
    $approved = $writer->vacationWorkflow($admin, ['action' => 'approve', 'command_id' => str_repeat('b',32),
        'request_id' => $receipt['request_id'], 'revision' => $receipt['revision'], 'plan_hash' => $preview['plan_hash'],
        'reason' => 'Synthetic V7 approval']);
    check($approved['state'] === 'approved' && count($approved['credited_record_ids']) === 1, 'Real V7 approval and credit exist before upgrade');
    $writer = $runtime = null;

    $terminal = [];
    foreach (['device' => 'terminal-devices.key', 'card' => 'terminal-cards.key'] as $purpose => $name) {
        $path = $instance.'/'.$name;
        file_put_contents($path, bin2hex(random_bytes(32)));
        $stat = lstat($path);
        $directoryStat = lstat($instance);
        $terminal[$purpose] = ['version' => 1, 'path' => $path, 'device' => $stat['dev'], 'inode' => $stat['ino'],
            'owner' => $stat['uid'], 'mode' => 0600, 'parent_device' => $directoryStat['dev'], 'parent_inode' => $directoryStat['ino'],
            'sha256' => hash_file('sha256', $path), 'database_profile_sha256' => ExistingApiKeyAdmission::databaseProfileDigest($old)];
    }
    $terminalPrefix = "FRAMEWORK_CHRONO_TERMINAL_HTTP_ENABLED=false\nFRAMEWORK_EXISTING_TERMINAL_KEYS_ENABLED=true\nFRAMEWORK_EXISTING_TERMINAL_KEY_ADMISSIONS=";
    $terminalFile = $parent.'/terminal.env';
    file_put_contents($terminalFile, $terminalPrefix.base64_encode(json_encode($terminal, JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))."\n");
    $keyHashes = [];
    foreach (['framework-app-key.env','jwt.key','encryption.key'] as $name) {
        $keyHashes[$name] = hash_file('sha256', $instance.'/'.$name);
    }
    $apiClaim = $instance.'/api-management-key.claim';
    file_put_contents($apiClaim, 'api-management-v1:'.ExistingApiKeyAdmission::databaseProfileDigest($old)."\n");
    $apiEnvironment = $instance.'/framework-api-key.env';
    $ldapSettings = $instance.'/ldap-settings-root-admission.json';
    $apiMetadata = json_decode(base64_decode(trim(explode('=',file_get_contents($apiEnvironment),2)[1]),true),true,32,JSON_THROW_ON_ERROR);
    $ldapMetadata = json_decode(file_get_contents($ldapSettings),true,32,JSON_THROW_ON_ERROR);

    $backup = $parent.'/cold-backup.sqlite';
    copy($dbPath, $backup);
    $dbHash = hash_file('sha256', $backup);
    $inspector = new VacationPlanningV8Upgrade($mapping);
    $previous = $files->openReadOnly($dbPath);
    $preserved = $inspector->preservedSource($previous);
    $previous = null;

    [$status] = artisan($root, $instance, $backup);
    check($status !== 0 && hash_file('sha256',$dbPath) === $dbHash, 'Offline operator acknowledgement required before any mutation');
    [$status] = artisan($root, $instance, $dbPath, ['--offline']);
    check($status !== 0 && !file_exists($instance.'/vacation-v8-upgrade.json'), 'Same-file backup is refused before fencing');

    // Reproduce a normal interrupted handoff after SQL commit using an unexpected stage file.
    $stage = $instance.'/vacation-v8-new-runtime-admission.json';
    file_put_contents($stage, "unknown-stage\n");
    [$status] = artisan($root, $instance, $backup, ['--offline']);
    check($status !== 0 && is_file($instance.'/vacation-v8-upgrade.json') && manifest($instance)->schemaProfile === 'vacation-requests-v7', 'Unexpected staged metadata preserves old manifest and blocks runtime');
    $pending = $files->openReadOnly($dbPath);
    check($pending->query('SELECT MAX(version) FROM app_migrations')->fetchColumn() === 8, 'Interrupted handoff already committed only the additive schema transaction');
    $pending = null;
    $runtime = new RuntimeDatabase($old, $files);
    try {
        $runtime->readConnection($old->configuration(), 'chrono');
        $blocked = false;
    } catch (Throwable) { $blocked = true; }
    check($blocked, 'A pending-fence installation refuses application connections');
    [$status] = artisan($root, $instance, $backup, ['--offline']);
    check($status !== 0, 'Interrupted operations do not retry automatically');
    unlink($stage);
    [$status, $result] = artisan($root, $instance, $backup, ['--offline', '--resume']);
    check($status === 0 && $result['schema_profile'] === 'vacation-planning-v8' && !file_exists($instance.'/vacation-v8-upgrade.json'), 'Exact offline resume finishes the V8 schema and metadata handoff');
    $new = manifest($instance);
    check($new->device === $old->device && $new->inode === $old->inode, 'Original database identity retained');
    check(hash_file('sha256',$backup) === $dbHash, 'Backup remains byte-identical');
    foreach ($keyHashes as $file=>$digest) {
        check(hash_file('sha256',$instance.'/'.$file) === $digest, 'Private root '.$file.' remains byte-identical');
    }
    $apiMetadata['database_profile_sha256'] = ExistingApiKeyAdmission::databaseProfileDigest($new);
    $currentApiMetadata = json_decode(base64_decode(trim(explode('=',file_get_contents($apiEnvironment),2)[1]),true),true,32,JSON_THROW_ON_ERROR);
    check($apiMetadata === $currentApiMetadata && file_get_contents($apiClaim) === 'api-management-v1:'.$apiMetadata['database_profile_sha256']."\n", 'API admission metadata and management claim rebind exactly');
    $ldapMetadata['database_profile_sha256'] = LdapSyncFileSources::databaseProfileDigest($new);
    check($ldapMetadata === json_decode(file_get_contents($ldapSettings),true,32,JSON_THROW_ON_ERROR), 'LDAP settings admission metadata rebinds exactly');
    $rebound = $terminal;
    foreach ($rebound as &$row) {
        check(hash_file('sha256',$row['path']) === $row['sha256'] && lstat($row['path'])['ino'] === $row['inode'], 'Terminal root bytes and inode retained');
        $row['database_profile_sha256'] = ExistingApiKeyAdmission::databaseProfileDigest($new);
    }
    unset($row);
    check(file_get_contents($terminalFile) === $terminalPrefix.base64_encode(json_encode($rebound, JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))."\n", 'Standard stopped terminal profile digest updated without enabling disabled ingress');
    $runtime = new RuntimeDatabase($new, $files);
    $read = $runtime->readConnection($new->configuration(), 'chrono');
    $pdo = $read->getPdo();
    check($inspector->preservedSource($pdo) === $preserved && att_one($pdo, 'SELECT planned_minutes FROM zeiterfassung WHERE id=?', [$approved['credited_record_ids'][0]])['planned_minutes'] === 360, 'All V7 rows including approved part-time vacation credits remain exact');
    $read->disconnect();
    $pdo = $read = $runtime = null;
    [$status, $result] = artisan($root, $instance, $backup, ['--offline']);
    check($status === 0 && $result['changed'] === false, 'Completed stopped upgrade accepts a no-change replay');

    $v8Backup = $parent.'/v8-cold-backup.sqlite';
    copy($dbPath, $v8Backup);
    $v8Hash = hash_file('sha256', $v8Backup);
    $contractInspector = new VacationPlanningV8Upgrade($mapping, targetVersion: 9);
    $v8 = $files->openReadOnly($dbPath);
    $v8Source = $contractInspector->preservedSource($v8);
    $v8 = null;
    $contractCommand = 'chrono:contract-account-v9';
    $stage = $instance.'/contract-v9-new-runtime-admission.json';
    file_put_contents($stage, "unexpected\n");
    [$status] = artisan($root, $instance, $v8Backup, ['--offline'], $contractCommand);
    check($status !== 0 && file_exists($instance.'/contract-v9-upgrade.json') && manifest($instance)->isVacationPlanningV8(),
        'Interrupted V9 metadata handoff retains the V8 manifest and private fence');
    try {
        (new RuntimeDatabase($new, $files))->readConnection($new->configuration(), 'chrono');
        $blocked = false;
    } catch (Throwable) { $blocked = true; }
    check($blocked, 'Pending V9 handoff refuses reads and writes');
    unlink($stage);
    [$status, $result] = artisan($root, $instance, $v8Backup, ['--offline', '--resume'], $contractCommand);
    $v9 = manifest($instance);
    check($status === 0 && $result['changed'] === true && $v9->isContractAccountV9()
        && $v9->vacationPlanningSchemaSignature() === $new->schemaSignature && hash_file('sha256', $v8Backup) === $v8Hash,
        'V9 resume retains byte-identical V8 backup and exact predecessor signature');
    $runtime = new RuntimeDatabase($v9, $files);
    $read = $runtime->readConnection($v9->configuration(), 'chrono');
    check($contractInspector->preservedSource($read->getPdo()) === $v8Source, 'Every existing V8 row survives V9 admission');
    $read->disconnect();
    [$status, $result] = artisan($root, $instance, $v8Backup, ['--offline'], $contractCommand);
    check($status === 0 && $result['changed'] === false, 'V9 completion accepts a no-change replay');

    $input = ['user_id' => (string)$owner->id, 'revision' => '0', 'employed_from' => '2025-01-01',
        'employed_through' => '', 'opening_on' => '2026-01-19', 'opening' => '-02:15',
        'reason' => 'Synthetic payroll opening', 'command_id' => str_repeat('5', 32)];
    $writer = $runtime->writer($context, new AuditFunctions(static fn () => $context));
    try {
        $writer->changeContractAccount($owner, $input);
        $blocked = false;
    } catch (\Illuminate\Auth\Access\AuthorizationException) { $blocked = true; }
    check($blocked, 'An employee cannot edit contract account terms');
    $writer->changeContractAccount($admin, $input);
    $writer->changeContractAccount($admin, $input);
    try {
        $writer->changeContractAccount($admin, ['command_id' => str_repeat('6', 32)] + $input);
        $blocked = false;
    } catch (AttendanceError $error) { $blocked = $error->status === 409; }
    check($blocked, 'An overlapping stale update cannot overwrite the first revision');
    $writer->changeContractAccount($admin, ['revision' => '1', 'opening' => '01:30',
        'command_id' => str_repeat('7', 32), 'reason' => 'Synthetic payroll correction'] + $input);
    $read = $runtime->readConnection($v9->configuration(), 'chrono');
    $history = $read->transaction(fn () => ContractAccountTerms::history($read->getPdo(), $owner->id, 1));
    check(array_column($history['entries'], 'opening_minutes') === [90, -135], 'Exact retry is idempotent and a correction retains the original minutes');
    $read->disconnect();
    $newRequest = $writer->vacationWorkflow($owner, ['action' => 'request', 'command_id' => str_repeat('8',32),
        'reason' => 'Synthetic V9 vacation request', 'start_date' => '2030-01-08', 'end_date' => '2030-01-08']);
    check($newRequest['state'] === 'pending', 'An existing vacation writer remains usable on V9');
    $writer = $runtime = $read = null;
    $v9Backup = $parent.'/v9-cold-backup.sqlite';
    copy($dbPath, $v9Backup);
    $v9Hash = hash_file('sha256', $v9Backup);
    $balanceInspector = new VacationPlanningV8Upgrade($mapping, targetVersion: 10);
    $v9Reader = $files->openReadOnly($dbPath);
    $v9Source = $balanceInspector->preservedSource($v9Reader);
    $v9Reader = null;
    $balanceCommand = 'chrono:contract-balance-v10';
    $stage = $instance.'/contract-v10-new-runtime-admission.json';
    file_put_contents($stage, "unexpected\n");
    [$status] = artisan($root, $instance, $v9Backup, ['--offline'], $balanceCommand);
    check($status !== 0 && file_exists($instance.'/contract-v10-upgrade.json') && manifest($instance)->isContractAccountV9(),
        'Interrupted V10 retains the V9 manifest and fence until resume');
    try {
        (new RuntimeDatabase($v9, $files))->readConnection($v9->configuration(), 'chrono');
        $blocked = false;
    } catch (Throwable) { $blocked = true; }
    check($blocked, 'A pending V10 handoff blocks runtime admission');
    unlink($stage);
    [$status, $result] = artisan($root, $instance, $v9Backup, ['--offline', '--resume'], $balanceCommand);
    $v10 = manifest($instance);
    check($status === 0 && $result['changed'] === true && $v10->isContractBalanceV10()
        && $v10->contractAccountSchemaSignature() === $v9->schemaSignature && hash_file('sha256', $v9Backup) === $v9Hash,
        'V10 resumes from the exact V9 lineage and retains the original cold backup');
    $runtime = new RuntimeDatabase($v10, $files);
    $read = $runtime->readConnection($v10->configuration(), 'chrono');
    check($balanceInspector->preservedSource($read->getPdo()) === $v9Source, 'V10 keeps existing account revisions, vacation and booking rows');
    $read->disconnect();
    [$status, $result] = artisan($root, $instance, $v9Backup, ['--offline'], $balanceCommand);
    check($status === 0 && $result['changed'] === false, 'Completed V10 accepts an exact no-change replay');

    $writer = $runtime->writer($context, new AuditFunctions(static fn () => $context));
    $adjustment = ['user_id' => (string)$owner->id, 'revision' => '2', 'effective_on' => '2026-01-19',
        'delta' => '+01:00', 'reason' => 'Synthetic payroll adjustment', 'command_id' => str_repeat('9', 32)];
    try {
        $writer->postContractBalanceEntry($owner, $adjustment);
        $blocked = false;
    } catch (\Illuminate\Auth\Access\AuthorizationException) { $blocked = true; }
    check($blocked, 'An employee cannot post a balance adjustment');
    try {
        $writer->postContractBalanceEntry($admin, ['revision' => '1'] + $adjustment);
        $blocked = false;
    } catch (AttendanceError $error) { $blocked = $error->status === 409; }
    check($blocked, 'A dated adjustment must use the current terms revision');
    try {
        $writer->postContractBalanceEntry($admin, ['effective_on' => '2026-01-18'] + $adjustment);
        $blocked = false;
    } catch (InvalidArgumentException) { $blocked = true; }
    check($blocked, 'An adjustment before the opening date is refused');
    $writer->postContractBalanceEntry($admin, $adjustment);
    $writer->postContractBalanceEntry($admin, $adjustment);
    $changedTerms = ['revision' => '2', 'opening_on' => '2026-01-20', 'command_id' => str_repeat('a',32)] + $input;
    try {
        $writer->changeContractAccount($admin, $changedTerms);
        $blocked = false;
    } catch (AttendanceError $error) { $blocked = $error->status === 422; }
    check($blocked, 'A terms revision cannot silently drop a posted adjustment');
    $writer->postContractBalanceEntry($admin, ['command_id' => str_repeat('b',32), 'delta' => '-01:00',
        'reason' => 'Synthetic payroll reversal'] + $adjustment);
    $writer->changeContractAccount($admin, $changedTerms);
    $read = $runtime->readConnection($v10->configuration(), 'chrono');
    $entries = $read->transaction(fn () => ContractBalanceEntries::history($read->getPdo(), $owner->id, 1));
    check(array_column($entries['entries'], 'delta_minutes') === [-60, 60]
        && array_column($entries['entries'], 'effective_on') === ['2026-01-19', '2026-01-19'],
        'An exact retry counts once and dated counter-entry retains the original after period change');
    $read->disconnect();
} finally {
    removeFixture($parent);
}
