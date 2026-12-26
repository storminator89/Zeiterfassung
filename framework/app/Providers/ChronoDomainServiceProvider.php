<?php

namespace App\Providers;

use App\Chrono\ChronoReads;
use App\Chrono\LegacyChronoReads;
use App\Chrono\LegacyLocalWebCorrectionWithdrawals;
use App\Chrono\LegacyLocalWebTerminalCredentialRevocations;
use App\Chrono\LegacyLocalWebTerminalDevicePairings;
use App\Chrono\LegacyLocalWebTerminalDeviceRevocations;
use App\Chrono\LegacyLocalWebTerminalModuleSettings;
use App\Chrono\LegacyLocalWebTerminalSites;
use App\Chrono\LocalWebCorrectionWithdrawals;
use App\Chrono\LocalWebTerminalCredentialRevocations;
use App\Chrono\LocalWebTerminalDevicePairings;
use App\Chrono\LocalWebTerminalDeviceRevocations;
use App\Chrono\LocalWebTerminalModuleSettings;
use App\Chrono\LocalWebTerminalSites;
use App\LegacyDatabase\AttendanceWriter;
use App\Terminal\AdmittedTerminalKeys;
use App\Terminal\LegacyTerminalProtocol;
use App\Terminal\TerminalProtocol;
use Illuminate\Support\ServiceProvider;
use LogicException;

final class ChronoDomainServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Lazy/scoped: registration and resolution open no DB or auth session.
        $this->app->scoped(ChronoReads::class, LegacyChronoReads::class);
        OperationBindings::web($this->app, LocalWebTerminalSites::class, LegacyLocalWebTerminalSites::class, 'terminal site');
        OperationBindings::web($this->app, LocalWebTerminalCredentialRevocations::class, LegacyLocalWebTerminalCredentialRevocations::class, 'terminal revocation');
        OperationBindings::web($this->app, LocalWebCorrectionWithdrawals::class, LegacyLocalWebCorrectionWithdrawals::class, 'correction withdrawal');
        OperationBindings::web($this->app, LocalWebTerminalDeviceRevocations::class, LegacyLocalWebTerminalDeviceRevocations::class, 'terminal device revocation');
        OperationBindings::web($this->app, LocalWebTerminalModuleSettings::class, LegacyLocalWebTerminalModuleSettings::class, 'terminal module settings');
        OperationBindings::web($this->app, LocalWebTerminalDevicePairings::class, LegacyLocalWebTerminalDevicePairings::class, 'terminal device enrollment');
        // Real backend, but no route, root-key binding or fallback is installed.
        // Check explicit key admission before resolving any writer/connection.
        $this->app->scoped(TerminalProtocol::class, function ($app): TerminalProtocol {
            if (! $app->bound(AdmittedTerminalKeys::class) || ! $app->bound(AttendanceWriter::class)) {
                throw new LogicException('Explicit terminal key sources and an admitted operation writer are required.');
            }
            $profile = null;
            if ($app->bound(\App\Terminal\AdmittedTerminalConfiguration::class)) {
                $profile = $app->make(\App\Terminal\AdmittedTerminalConfiguration::class);
                $profile->assertCurrent($app);
            }
            $keys = $app->make(AdmittedTerminalKeys::class);
            if (! $keys instanceof AdmittedTerminalKeys) {
                throw new LogicException('Explicit existing terminal key sources are required.');
            }
            $writer = $app->make(AttendanceWriter::class);
            if (! $writer instanceof AttendanceWriter) {
                throw new LogicException('An admitted operation-scoped terminal writer is required.');
            }

            return new LegacyTerminalProtocol($writer, $keys,
                $profile === null ? null : static fn () => $profile->assertCurrent($app));
        });
    }

    public function boot(): void
    {
        // No route by default, no key/writer resolution or source binding here.
        // Runtime gating in the adapter also closes an older compiled route.
        if ($this->app->make('config')->get('chrono_terminal.http_enabled', false) === true) {
            $this->loadRoutesFrom($this->app->basePath('routes/terminal.php'));
        }
    }

}
