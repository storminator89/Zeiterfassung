<?php

namespace App\Providers;

use App\Accounts\IntakePolicyAccess;
use App\Accounts\IntakePolicyStore;
use App\Auth\AccountLifecycleWebIdentity;
use App\Auth\FirstAdminSetup;
use App\Auth\SelfRegistration;
use App\Chrono\DatabaseSnapshotExport;
use App\Chrono\LegacyLocalWebAbsences;
use App\Chrono\LegacyLocalWebAdminUserMutations;
use App\Chrono\LegacyLocalWebAdminUsers;
use App\Chrono\LegacyLocalWebAttendance;
use App\Chrono\LegacyLocalWebCarryIn;
use App\Chrono\LegacyLocalWebCorrections;
use App\Chrono\LegacyLocalWebDepartments;
use App\Chrono\LegacyLocalWebHolidayRefill;
use App\Chrono\LegacyLocalWebLdapSync;
use App\Chrono\LegacyLocalWebPauseSettings;
use App\Chrono\LegacyLocalWebWorkModels;
use App\Chrono\LocalWebAbsences;
use App\Chrono\LocalWebAdminUserMutations;
use App\Chrono\LocalWebAdminUsers;
use App\Chrono\LocalWebAttendance;
use App\Chrono\LocalWebCarryIn;
use App\Chrono\LocalWebCorrections;
use App\Chrono\LocalWebDepartments;
use App\Chrono\LocalWebHolidayRefill;
use App\Chrono\LocalWebLdapSync;
use App\Chrono\LocalWebPauseSettings;
use App\Chrono\LocalWebWorkModels;
use App\Ldap\AdmittedLdapSettingsCipher;
use App\Ldap\LdapSyncTransport;
use App\LegacyDatabase\RuntimeDatabase;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(FirstAdminSetup::class, fn ($app) => new FirstAdminSetup(
            $app->make('config'), $app->make('hash'),
            OperationBindings::writer($app, 'No admitted operation-scoped first-admin writer is configured.'),
        ));
        OperationBindings::web($this->app, LocalWebAdminUserMutations::class, LegacyLocalWebAdminUserMutations::class, 'user-mutation');
        // Pure/lazy service only. No default directory, root loader or connection.
        $this->app->scoped(LocalWebLdapSync::class, fn ($app) => new LegacyLocalWebLdapSync(
            $app->make('auth'), $app->make('db'), self::intakeStore($app),
            function () use ($app): LdapSyncTransport {
                if (! $app->bound(LdapSyncTransport::class)) { throw new LogicException('No admitted LDAP sync transport.'); }
                return $app->make(LdapSyncTransport::class);
            },
            function () use ($app): AdmittedLdapSettingsCipher {
                if (! $app->bound(AdmittedLdapSettingsCipher::class)) { throw new LogicException('No admitted existing LDAP settings root.'); }
                return $app->make(AdmittedLdapSettingsCipher::class);
            },
            OperationBindings::writer($app, 'No admitted LDAP sync writer.'), $app->make(AccountLifecycleWebIdentity::class),
        ));
        $this->app->scoped(IntakePolicyAccess::class, fn ($app) => new IntakePolicyAccess(
            $app->bound(RuntimeDatabase::class) && $app->make(RuntimeDatabase::class)->isIntakePolicyV4(),
            $app->make('auth'), $app->make('db'), self::intakeStore($app),
            OperationBindings::writer($app, 'No admitted operation-scoped intake policy writer is configured.'),
            $app->make(AccountLifecycleWebIdentity::class),
        ));
        $this->app->scoped(SelfRegistration::class, fn ($app) => new SelfRegistration(
            $app->make('config'), $app->make('hash'),
            OperationBindings::writer($app, 'No admitted operation-scoped registration writer is configured.'), $app->make(IntakePolicyAccess::class),
        ));
        $this->app->scoped(DatabaseSnapshotExport::class, function ($app): DatabaseSnapshotExport {
            // No autowired/default/environment source. Construction is pure;
            // only the fixed guarded operation may open its private source.
            if (! $app->bound(RuntimeDatabase::class)) {
                throw new LogicException('No explicitly admitted database snapshot source is configured.');
            }

            return new DatabaseSnapshotExport($app->make('auth'), $app->make(RuntimeDatabase::class));
        });
        OperationBindings::web($this->app, LocalWebAttendance::class, LegacyLocalWebAttendance::class);
        OperationBindings::web($this->app, LocalWebCorrections::class, LegacyLocalWebCorrections::class);
        OperationBindings::web($this->app, LocalWebWorkModels::class, LegacyLocalWebWorkModels::class);
        OperationBindings::web($this->app, LocalWebPauseSettings::class, LegacyLocalWebPauseSettings::class);
        OperationBindings::web($this->app, LocalWebHolidayRefill::class, LegacyLocalWebHolidayRefill::class);
        OperationBindings::web($this->app, LocalWebDepartments::class, LegacyLocalWebDepartments::class);
        $this->app->scoped(LocalWebAdminUsers::class, fn ($app) => new LegacyLocalWebAdminUsers(
            $app->make('auth'),
            OperationBindings::writer($app), $app->make(IntakePolicyAccess::class),
        ));
        OperationBindings::web($this->app, LocalWebCarryIn::class, LegacyLocalWebCarryIn::class);
        OperationBindings::web($this->app, LocalWebAbsences::class, LegacyLocalWebAbsences::class);
    }

    private static function intakeStore(Container $app): IntakePolicyStore
    {
        $runtime = $app->bound(RuntimeDatabase::class) ? $app->make(RuntimeDatabase::class) : null;

        return new IntakePolicyStore($runtime?->vacationAdmission());
    }
}
