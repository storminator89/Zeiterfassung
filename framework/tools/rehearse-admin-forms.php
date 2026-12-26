<?php

use App\Auth\LegacyUser;
use App\Chrono\ChronoReads;
use App\Chrono\LocalWebPauseSettings;
use App\Http\Admin\AdminAccess;
use App\Http\Admin\AdminForm;
use App\Http\Admin\AdminResponse;
use App\Http\Admin\HolidaySession;
use App\Http\Controllers\LocalWebAdminPauseSettingsController;
use App\View\ExistingUi\AdminPauseSettingsPage;
use App\View\ExistingUi\Interactions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app->make('config')->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
$app->make('config')->set('session.driver', 'array');
$auth = $app->make('auth');
$check = static function (bool $ok, string $test): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
};
$refuses = static function (Closure $attempt): void {
    try {
        $attempt();
    } catch (AuthorizationException) {
        return;
    }
    throw new RuntimeException('Expected an admin permission refusal');
};

$access = new AdminAccess($auth, new Interactions(adminPauseSettings: true));
$fields = $access->supported($app->make(ChronoReads::class));
$check(isset($fields['add_user'], $fields['add_department'], $fields['update_pause_settings'])
    && array_intersect(['sync_ldap', 'edit_user', 'revoke_ldap_sessions', 'refill_holidays', 'api_management'], array_keys($fields)) === [],
    'Inactive administration capabilities remain absent');
$tokens = ['csrf_token' => 'fixture', '_token' => 'fixture'];
$pause = ['update_pause_settings' => '1', 'hours_threshold' => ['6'], 'minimum_pause' => ['30']];
$check(AdminForm::action($pause + $tokens, $fields, false) === 'update_pause_settings'
    && AdminForm::payload($pause + $tokens) === $pause, 'Business commands retain their fields without transport tokens');
$check(AdminForm::payload(['update_intake_policy' => '1', 'revision' => '2'] + $tokens, 'update_intake_policy')
    === ['revision' => '2'], 'Policy command removes the selector');
$refuses(fn () => AdminForm::action(['add_user' => '1'], $fields, false));

$recorder = new class implements LocalWebPauseSettings {
    public array $commands = [];
    public function apply(array $command): void { $this->commands[] = $command; }
};
$app->instance(LocalWebPauseSettings::class, $recorder);
$controller = $app->make(LocalWebAdminPauseSettingsController::class);
$admin = (new LegacyUser)->newFromBuilder(['id' => 1, 'role' => 'admin', 'auth_source' => 'local', 'auth_generation' => 8], 'chrono');
$guard = $auth->guard('web');
$guard->setUser($admin);
$post = static fn (array $form) => $controller->store(Request::create('/admin.php', 'POST', $form));
foreach ([$tokens, ['unknown' => '1'], ['update_pause_settings' => null], ['api_management' => '1'],
    $pause + ['add_user' => '1'], $pause + ['extra' => '1']] as $invalid) {
    $check($post($invalid)->getStatusCode() === 400, 'Unknown or mixed admin command');
}
$check($recorder->commands === [], 'Rejected forms must not reach an action');
$guard->setUser((new LegacyUser)->newFromBuilder(['id' => 2, 'role' => 'admin', 'auth_source' => 'ldap'], 'chrono'));
$refuses(fn () => $post(['add_user' => '1']));
$check($post($pause + $tokens)->getStatusCode() === 302 && $recorder->commands === [$pause], 'One permitted business change');
$guard->setUser((new LegacyUser)->newFromBuilder(['id' => 3, 'role' => 'supervisor', 'auth_source' => 'local'], 'chrono'));
$refuses(fn () => $post($pause));
$check(count($recorder->commands) === 1 && $app->make('db')->getConnections() === [], 'No implicit connection or second write');

$local = new AdminPauseSettingsPage([], localSecurityControls: true);
$directory = new AdminPauseSettingsPage([]);
$check($local->section('users') === 'users' && $local->section([]) === 'users'
    && $directory->section('users') === 'departments' && $directory->section('access') === 'departments'
    && $directory->section('rules') === 'rules', 'Only offered sections can be selected');

$request = Request::create('/admin.php');
$session = $app->make('session')->driver('array');
$request->setLaravelSession($session);
$draft = ['actor' => 1, 'generation' => $admin->auth_generation, 'loaded_at' => time(), 'token' => str_repeat('a', 64),
    'json' => '[]', 'year' => '2026', 'preview' => []];
$session->put('chrono_holiday_automatic', $draft);
$check(HolidaySession::draft($request, $admin) === $draft, 'Current own holiday draft');
foreach ([['actor' => 2], ['generation' => 0], ['loaded_at' => time() - 601], ['loaded_at' => time() + 120]] as $change) {
    $session->put('chrono_holiday_automatic', $change + $draft);
    $check(HolidaySession::draft($request, $admin) === null, 'Refuse foreign, stale or future holiday drafts');
}
$receipt = ['year' => 2026, 'inserted' => 1, 'unchanged' => 2, 'conditional_omitted' => 0];
$session->put('chrono_holiday_refill_receipt', ['actor' => 1, 'result' => $receipt + ['region' => 'BW', 'ignored' => true]]);
$check(HolidaySession::receipt($request, $admin) === $receipt && HolidaySession::receipt($request, $admin) === null,
    'Limited holiday receipt is consumed exactly once');
$failure = AdminResponse::privateText('Synthetic refusal', 409);
$check($failure->getStatusCode() === 409 && $failure->headers->hasCacheControlDirective('no-store')
    && $failure->headers->get('X-Content-Type-Options') === 'nosniff'
    && $failure->headers->get('Referrer-Policy') === 'no-referrer', 'Private error response headers');
echo "PASS admin actions, local controls, scoped holiday drafts and response headers\n";
