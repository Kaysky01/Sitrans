<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Tenancy\Actions\SetupTenantRolesAction;
use App\Support\Access\RoleDefinitions;
use App\Support\Tenant\TenantManager;
use Illuminate\Console\Command;
use Spatie\Permission\PermissionRegistrar;

class SyncTenantPermissionsCommand extends Command
{
    protected $signature = 'sitrans:sync-permissions';

    protected $description = 'Backfill global permissions and role assignments for every existing tenant';

    public function handle(SetupTenantRolesAction $setup): int
    {
        return app(TenantManager::class)->bypass(function () use ($setup): int {
            $tenants = Tenant::query()->orderBy('id')->get();
            $registrar = app(PermissionRegistrar::class);
            $fixed = 0;

            $bar = $this->output->createProgressBar($tenants->count());

            foreach ($tenants as $tenant) {
                // 1) Izin tiap peran mengikuti RoleDefinitions terbaru.
                $setup->execute($tenant);

                // 2) Peran spatie tiap anggota mengikuti peran di keanggotaan
                //    (tenant_user.role) — sumber yang dipakai label & pengecekan
                //    Owner. Peran yang tidak sinkron membuat staf bisa membuka
                //    menu peran lain.
                $registrar->setPermissionsTeamId($tenant->getKey());

                /** @var User $member */
                foreach ($tenant->users()->get() as $member) {
                    $role = (string) $member->pivot->role;

                    if (! array_key_exists($role, RoleDefinitions::map())) {
                        continue;
                    }

                    $member->unsetRelation('roles');
                    $current = $member->roles()->pluck('name')->all();

                    if ($current !== [$role]) {
                        $member->syncRoles([$role]);
                        $fixed++;
                    }
                }

                $bar->advance();
            }

            $registrar->setPermissionsTeamId(null);
            $registrar->forgetCachedPermissions();

            $bar->finish();
            $this->newLine();
            $this->info($tenants->count().' tenant disinkronkan, '.$fixed.' peran staf diperbaiki.');

            return self::SUCCESS;
        });
    }
}
