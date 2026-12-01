<?php
/** Stopped-only verification/rebinding of a private, already verified hosting snapshot. */
require '/opt/chrono/framework/vendor/autoload.php';

use App\Api\ExistingApiKeyAdmission;
use App\LegacyDatabase\OfflineFiles;
use App\LegacyDatabase\RuntimeAdmission;
use App\LegacyDatabase\RuntimeDatabase;
use App\Terminal\ExistingTerminalRootAdmission;

function check(bool $valid): void
{
    if (!$valid) {
        throw new RuntimeException('Unexpected recovery metadata.');
    }
}

function privateFile(string $path): array
{
    $stat = lstat($path);
    check($stat !== false && realpath($path) === $path && is_file($path)
        && $stat['uid'] === posix_geteuid() && $stat['nlink'] === 1
        && in_array($stat['mode'] & 07777, [0400, 0600], true));
    return $stat;
}

function privateDirectory(string $path): array
{
    $stat = lstat($path);
    check($stat !== false && realpath($path) === $path && is_dir($path)
        && $stat['uid'] === posix_geteuid() && ($stat['mode'] & 07777) === 0700);
    return $stat;
}

function configJson(string $bytes): array
{
    $data = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
    check(is_array($data));
    return $data;
}

function envMetadata(string $path, string $pattern): array
{
    privateFile($path);
    $bytes = file_get_contents($path);
    check(is_string($bytes) && preg_match($pattern, $bytes, $match) === 1);
    $decoded = base64_decode($match[1], true);
    check(is_string($decoded));
    return configJson($decoded);
}

function reconcileKey(array $metadata, string $keyPath, array $originalDirectory, array $directory,
    string $oldDigest, string $newDigest, bool $restore): array
{
    $stat = privateFile($keyPath);
    check(($metadata['path'] ?? null) === $keyPath && ($metadata['version'] ?? null) === 1
        && ($metadata['owner'] ?? null) === $stat['uid']
        && ($metadata['mode'] ?? null) === ($stat['mode'] & 07777)
        && ($metadata['parent_device'] ?? null) === $originalDirectory[0]
        && ($metadata['parent_inode'] ?? null) === $originalDirectory[1]
        && ($metadata['database_profile_sha256'] ?? null) === $oldDigest
        && ($metadata['sha256'] ?? null) === hash_file('sha256', $keyPath)
        && ($restore || ($metadata['device'] === $stat['dev'] && $metadata['inode'] === $stat['ino'])));
    return array_replace($metadata, ['device' => $stat['dev'], 'inode' => $stat['ino'],
        'parent_device' => $directory['dev'], 'parent_inode' => $directory['ino'],
        'database_profile_sha256' => $newDigest]);
}

function publish(string $path, string $contents): void
{
    $stage = $path.'.hosting-stage';
    $handle = fopen($stage, 'xb');
    check($handle !== false);
    try {
        check(fwrite($handle, $contents) === strlen($contents) && fflush($handle) && fsync($handle));
    } finally { fclose($handle); }
    check(rename($stage, $path));
}

umask(0077);
set_error_handler(static function (int $severity): bool {
    if ((error_reporting() & $severity) === 0) { return false; }
    throw new RuntimeException('Hosting recovery I/O failed.');
});
try {
    $parent = '/var/lib/chrono-laravel';
    $instance = $argv[1] ?? '';
    $mode = $argv[2] ?? '';
    check(PHP_SAPI === 'cli' && posix_geteuid() > 0 && count($argv) === 3
        && preg_match('/\Achrono-fresh-[a-f0-9]{24}\z/', $instance) === 1
        && in_array($mode, ['--verify', '--rebind-staged'], true));
    $restore = $mode === '--rebind-staged';
    $directory = $parent.'/'.$instance;
    privateDirectory($parent);
    $directoryState = privateDirectory($directory);
    $databasePath = $directory.'/application.sqlite';
    $manifestPath = $directory.'/runtime-admission.json';
    $db = privateFile($databasePath);
    privateFile($manifestPath);
    privateFile($directory.'/setup-closed');
    check(file_get_contents($directory.'/setup-closed') === "closed\n");
    $appKeyPath = $directory.'/framework-app-key.env';
    privateFile($appKeyPath);
    check(preg_match('/\AFRAMEWORK_APP_KEY=base64:[A-Za-z0-9+\/]{43}=\n\z/', file_get_contents($appKeyPath)) === 1);
    foreach (['application.sqlite-wal','application.sqlite-shm','application.sqlite-journal','device-rebind.pending',
        'vacation-v7-upgrade.json','vacation-v8-upgrade.json','contract-v9-upgrade.json','contract-v10-upgrade.json',
        'ldap-settings-root-admission.json','framework-ldap-key.env','setup-profile.json',
        'operator-setup-token.txt','local-first-user-setup.json'] as $name) {
        check(!file_exists($directory.'/'.$name) && !is_link($directory.'/'.$name));
    }
    $manifest = configJson(file_get_contents($manifestPath));
    $old = RuntimeAdmission::fromConfiguration($manifest);
    check($old->path === $databasePath && $old->isVacationWorkflowProfile());
    check($restore || ($old->device === $db['dev'] && $old->inode === $db['ino']));
    $manifest['device'] = $db['dev'];
    $manifest['inode'] = $db['ino'];
    $current = RuntimeAdmission::fromConfiguration($manifest);
    $oldDigest = ExistingApiKeyAdmission::databaseProfileDigest($old);
    $newDigest = ExistingApiKeyAdmission::databaseProfileDigest($current);
    $terminalPath = $parent.'/terminal.env';
    $terminal = envMetadata($terminalPath, '/\AFRAMEWORK_CHRONO_TERMINAL_HTTP_ENABLED=true\nFRAMEWORK_EXISTING_TERMINAL_KEYS_ENABLED=true\nFRAMEWORK_EXISTING_TERMINAL_KEY_ADMISSIONS=([A-Za-z0-9+\/=]+)\n\z/');
    check(array_keys($terminal) === ['device', 'card']);
    $originalDirectory = [$terminal['device']['parent_device'], $terminal['device']['parent_inode']];
    check($originalDirectory[0] === $old->device && ($restore || $originalDirectory[1] === $directoryState['ino']));
    foreach (['device' => 'terminal-devices.key', 'card' => 'terminal-cards.key'] as $purpose => $name) {
        ExistingTerminalRootAdmission::fromConfiguration($terminal[$purpose], $old, $purpose);
        $terminal[$purpose] = reconcileKey($terminal[$purpose], $directory.'/'.$name, $originalDirectory,
            $directoryState, $oldDigest, $newDigest, $restore);
        ExistingTerminalRootAdmission::fromConfiguration($terminal[$purpose], $current, $purpose);
    }
    $updates = [$terminalPath => "FRAMEWORK_CHRONO_TERMINAL_HTTP_ENABLED=true\nFRAMEWORK_EXISTING_TERMINAL_KEYS_ENABLED=true\nFRAMEWORK_EXISTING_TERMINAL_KEY_ADMISSIONS=".
        base64_encode(json_encode($terminal, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))."\n"];
    $apiPath = $directory.'/framework-api-key.env';
    $claimPath = $directory.'/api-management-key.claim';
    if (file_exists($apiPath) || is_link($apiPath)) {
        $api = envMetadata($apiPath, '/\AFRAMEWORK_FRESH_API_KEY_ADMISSION=([A-Za-z0-9+\/=]+)\n\z/');
        ExistingApiKeyAdmission::fromConfiguration($api, $old);
        $api = reconcileKey($api, $directory.'/jwt.key', $originalDirectory, $directoryState, $oldDigest, $newDigest, $restore);
        ExistingApiKeyAdmission::fromConfiguration($api, $current);
        $updates[$apiPath] = 'FRAMEWORK_FRESH_API_KEY_ADMISSION='.base64_encode(json_encode($api, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))."\n";
    } else {
        check(!file_exists($directory.'/jwt.key') && !is_link($directory.'/jwt.key'));
    }
    if (file_exists($claimPath) || is_link($claimPath)) {
        privateFile($claimPath);
        check(isset($updates[$apiPath]) && file_get_contents($claimPath) === 'api-management-v1:'.$oldDigest."\n");
        $updates[$claimPath] = 'api-management-v1:'.$newDigest."\n";
    }
    if ($restore) {
        // Rebind exclusively inside a private staging mount. The Runtime must
        // see the new exact canonical manifest before it can open this copy.
        $updates[$manifestPath] = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        foreach ($updates as $path => $contents) { publish($path, $contents); }
    }
    $runtime = new RuntimeDatabase($current, new OfflineFiles(['/opt/chrono','/opt/chrono/framework','/opt/chrono/framework/public']));
    $connection = $runtime->readConnection($current->configuration(), 'chrono');
    try {
        check($connection->getPdo()->query('PRAGMA quick_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok']);
    } finally { $connection->disconnect(); }
    echo $restore ? "Staged restore verified.\n" : "Stopped instance verified.\n";
} catch (Throwable) {
    fwrite(STDERR, "Hosting verification refused. Keep the instance stopped and inspect the private state.\n");
    exit(1);
}
