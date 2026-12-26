<?php

use App\LegacyDatabase\AttendanceWriter;
use App\LegacyDatabase\AuditContext;
use App\LegacyDatabase\AuditFunctions;
use App\Terminal\TerminalForm;
use Illuminate\Contracts\Console\Kernel;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    http_response_code(404);
    exit(1);
}

umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/support/LegacyWriterFixture.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$ensure = static function (bool $ok, string $test): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
};
$refuses = static function (Closure $command, int $status) use ($ensure): void {
    try {
        $command();
    } catch (AttendanceError $error) {
        $ensure($status === $error->status, 'Unexpected terminal refusal status');
        return;
    }
    throw new RuntimeException('Expected terminal refusal');
};

foreach ([null, 1, [], '0', '-1', '+1', "1\n", ' 1', '01', str_repeat('9', 24)] as $invalid) {
    $ensure(TerminalForm::identifier($invalid) === null, 'Reject invalid form identifier');
}
$ensure(TerminalForm::identifier((string) PHP_INT_MAX) === PHP_INT_MAX
    && TerminalForm::name(' Raum 1 ') === 'Raum 1'
    && TerminalForm::name(str_repeat('ü', 51)) === null, 'Identifier and byte limits');

$fixture = LegacyWriterFixture::adopt($kernel, LegacyWriterFixture::source(LegacyWriterFixture::mapping()));
$writer = static function () use ($app, $fixture): AttendanceWriter {
    [$pdo, $configuration] = $fixture->open();

    return new AttendanceWriter($pdo, $configuration, $app->make(AuditContext::class), $app->make(AuditFunctions::class));
};
[$db] = $fixture->open();
$version = hash('sha256', att_one($db, 'SELECT password FROM users WHERE id=2')['password']);
$previous = getenv('APP_TERMINAL_ENABLED');
try {
    putenv('APP_TERMINAL_ENABLED=0');
    $refuses(fn () => $writer()->saveTerminalModuleSettings(2, $version, true), 409);
    putenv('APP_TERMINAL_ENABLED=1');
    $writer()->createTerminalSite(2, '  Testpraxis  ');
    $site = att_one($db, "SELECT id FROM terminal_sites WHERE name='Testpraxis'")['id'];
    $writer()->saveTerminalModuleSettings(2, $version, true);
    $ensure(attendance_enabled($db), 'Module enabled');
    $refuses(fn () => $writer()->createTerminalDevicePairing(2, str_repeat('0', 64), 'Tablet', (string) $site), 401);
    $ensure($db->query('SELECT COUNT(*) FROM terminals')->fetchColumn() === 0, 'Stale actor leaves no device');
    $device = $writer()->createTerminalDevicePairing(2, $version, 'Tablet', (string) $site);
    $record = att_one($db, 'SELECT generation,pairing_hash FROM terminals WHERE id=?', [$device->deviceId]);
    $code = $device->takeCode();
    $ensure($record['pairing_hash'] === hash('sha256', $code), 'Confirmed enrollment matches one-time display');
    try {
        $device->takeCode();
        throw new RuntimeException('Repeated display should fail');
    } catch (LogicException) {
        // A confirmed enrollment code is displayed at most once.
    }
    $pin = (string) random_int(10000000, 99999999);
    $writer()->saveTerminalCredential(2, $version, [
        'user_id' => '1', 'site_id' => (string) $site, 'employee_code' => 'TEST-1', 'pin' => $pin, 'card' => '',
    ]);
    $credential = att_one($db, 'SELECT enabled,pin_hash FROM employee_credentials WHERE user_id=1');
    $ensure($credential['enabled'] === 1 && password_verify($pin, $credential['pin_hash']), 'Credential activated');
    $refuses(fn () => $writer()->revokeTerminalCredential(1, $version, '1'), 401);
    $ensure($db->query('SELECT enabled FROM employee_credentials WHERE user_id=1')->fetchColumn() === 1, 'Member refusal leaves credential active');
    $writer()->revokeTerminalCredential(2, $version, '1');
    $writer()->revokeTerminalDevice(2, $version, (string) $device->deviceId);
    $revoked = att_one($db, 'SELECT enabled,generation,pairing_hash,pairing_expires FROM terminals WHERE id=?', [$device->deviceId]);
    $ensure($revoked['enabled'] === 0 && $revoked['generation'] !== $record['generation']
        && $revoked['pairing_hash'] === null && $revoked['pairing_expires'] === null
        && $db->query('SELECT enabled FROM employee_credentials WHERE user_id=1')->fetchColumn() === 0, 'Device and credential revoked');
    $writer()->saveTerminalModuleSettings(2, $version, false);
    $ensure(!attendance_enabled($db), 'Module disabled');
    $log = $db->query("SELECT * FROM audit_log WHERE actor='web:2' AND reason='terminals.php'")->fetchAll(PDO::FETCH_ASSOC);
    $ensure(count($log) >= 3 && !str_contains(serialize($log), $code)
        && !str_contains(serialize($log), $credential['pin_hash']), 'Audit context retained without credentials');
    $ensure($fixture->backupsUnchanged() && !$fixture->hasSidecars() && !$db->inTransaction(), 'Clean operation boundaries');
    echo "PASS terminal setup, guarded pairing, credentials, revocations and audit context\n";
} finally {
    putenv($previous === false ? 'APP_TERMINAL_ENABLED' : 'APP_TERMINAL_ENABLED='.$previous);
}
