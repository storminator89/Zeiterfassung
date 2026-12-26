<?php

use App\Auth\LegacyUser;
use App\Chrono;
use App\LegacyDatabase\AttendanceWriter;
use App\LegacyDatabase\OperationWriter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Console\Kernel;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$config = $app->make('config');
$database = $app->make('db');
$config->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
$config->set('session.driver', 'array');

$ensure = static function (bool $ok, string $test): void {
    if (! $ok) {
        throw new RuntimeException($test);
    }
};
$refuses = static function (Closure $attempt, string $expected, string $test) use ($ensure): void {
    try {
        $attempt();
    } catch (Throwable $error) {
        $ensure($error::class === $expected, $test.' returned '.$error::class);
        return;
    }
    throw new RuntimeException($test.' unexpectedly succeeded');
};

$adminOnly = [
    Chrono\LocalWebAdminUserMutations::class => static fn ($service) => $service->apply([]),
    Chrono\LocalWebAdminUsers::class => static fn ($service) => $service->create([]),
    Chrono\LocalWebCarryIn::class => static fn ($service) => $service->replace('0'),
    Chrono\LocalWebDepartments::class => static fn ($service) => $service->apply([]),
    Chrono\LocalWebHolidayRefill::class => static fn ($service) => $service->apply([]),
    Chrono\LocalWebPauseSettings::class => static fn ($service) => $service->apply([]),
    Chrono\LocalWebWorkModels::class => static fn ($service) => $service->apply([]),
    Chrono\LocalWebTerminalCredentialRevocations::class => static fn ($service) => $service->revoke([]),
    Chrono\LocalWebTerminalDevicePairings::class => static fn ($service) => $service->create([]),
    Chrono\LocalWebTerminalDeviceRevocations::class => static fn ($service) => $service->revoke([]),
    Chrono\LocalWebTerminalModuleSettings::class => static fn ($service) => $service->save([]),
    Chrono\LocalWebTerminalSites::class => static fn ($service) => $service->create([]),
];
$commands = $adminOnly + [
    Chrono\LocalWebAbsences::class => static fn ($service) => $service->create('2026-03-01', '2026-03-02', 'Urlaub'),
    Chrono\LocalWebAttendance::class => static fn ($service) => $service->transition('synthetic', 'start'),
    Chrono\LocalWebCorrections::class => static fn ($service) => $service->apply([]),
    Chrono\LocalWebCorrectionWithdrawals::class => static fn ($service) => $service->withdraw([]),
];
$ensure(! $app->bound(AttendanceWriter::class), 'Requires inactive writer profile');
foreach ($commands as $contract => $attempt) {
    $service = $app->make($contract);
    $ensure($service instanceof $contract && $service === $app->make($contract), 'Scoped '.$contract);
    $refuses(static fn () => $attempt($service), AuthenticationException::class, 'Anonymous '.$contract);
}
$ensure($database->getConnections() === [], 'Service construction and anonymous commands must remain offline');

$guard = $app->make('auth')->guard('web');
$authenticate = static function (string $role, string $source = 'local', string $password = 'synthetic') use ($guard): void {
    $guard->setUser((new LegacyUser)->newFromBuilder([
        'id' => 42, 'role' => $role, 'auth_source' => $source, 'password' => $password,
    ], 'chrono'));
};
$authenticate('admin');
$sites = $app->make(Chrono\LocalWebTerminalSites::class);
$create = static fn () => $sites->create(['action' => 'site', 'name' => 'Fixture']);
$refuses($create, LogicException::class, 'Missing binding');
$refuses(static fn () => OperationWriter::resolve(static fn () => new stdClass), LogicException::class, 'Wrong resolver type');

$resolutions = 0;
$app->bind(AttendanceWriter::class, static function () use (&$resolutions): never {
    ++$resolutions;
    throw new RuntimeException('Synthetic writer probe');
});
$authenticate('supervisor');
foreach ($adminOnly as $contract => $attempt) {
    $refuses(static fn () => $attempt($app->make($contract)), AuthorizationException::class, 'Non-admin '.$contract);
}
$authenticate('admin', 'ldap');
$refuses($create, AuthenticationException::class, 'Local-only terminal site');
$authenticate('admin', 'local', '');
$refuses(static fn () => $app->make(Chrono\LocalWebTerminalDeviceRevocations::class)->revoke([]),
    AuthenticationException::class, 'Missing password version');
$authenticate('admin');
$refuses(static fn () => $sites->create(['action' => 'site', 'id' => 'unknown']),
    InvalidArgumentException::class, 'Mixed site command');
$ensure($resolutions === 0, 'A refused operation must not request a writer');
$refuses($create, RuntimeException::class, 'First operation');
$refuses($create, RuntimeException::class, 'Second operation');
$ensure($resolutions === 2 && $database->getConnections() === [], 'Resolve each operation separately without opening a DB');

echo "PASS lazy web services, profile and role gates, command checks and writer lifetime\n";
