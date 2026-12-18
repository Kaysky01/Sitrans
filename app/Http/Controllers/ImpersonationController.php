<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Access\RoleDefinitions;
use App\Support\Audit\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Lets a platform super admin step into a cafe to reproduce a problem.
 *
 * Super admin tetap login di guard `admin` (/admin); owner kafe dimasukkan ke
 * guard `web` (/app) di browser yang sama. Selesai = keluar dari guard `web`
 * saja, sesi admin tidak tersentuh.
 */
class ImpersonationController extends Controller
{
    public function start(Request $request, Tenant $tenant): RedirectResponse
    {
        $admin = Auth::guard('admin')->user();

        abort_unless($admin instanceof User && $admin->is_super_admin, 403);
        abort_if($request->session()->has('impersonator_id'), 403, 'Sudah dalam mode masuk sebagai.');

        $target = $tenant->users()
            ->wherePivot('role', RoleDefinitions::OWNER)
            ->wherePivot('is_active', true)
            ->orderBy('tenant_user.id')
            ->first()
            ?? $tenant->users()->wherePivot('is_active', true)->orderBy('tenant_user.id')->first();

        if ($target === null) {
            return redirect()
                ->route('filament.admin.resources.tenants.index')
                ->with('impersonation_error', 'Kafe ini belum memiliki pengguna aktif untuk dimasuki.');
        }

        $request->session()->put('impersonator_id', $admin->getKey());
        $request->session()->put('active_tenant_id', $tenant->getKey());
        $request->session()->regenerate();

        Auth::guard('web')->login($target);

        app(ActivityLogger::class)->log(
            'impersonation.start',
            $admin->name.' masuk sebagai '.$target->name.' di '.$tenant->name,
            $tenant,
            ['target_user_id' => $target->getKey()],
            tenant: $tenant,
            user: $admin,
        );

        return redirect()->route('filament.app.pages.dashboard');
    }

    public function stop(Request $request): RedirectResponse
    {
        $adminId = $request->session()->get('impersonator_id');
        $admin = $adminId !== null ? User::find($adminId) : null;
        $tenant = Tenant::find($request->session()->get('active_tenant_id'));

        abort_unless($adminId !== null, 403);

        // Tutup hanya sesi kafe; sesi admin (guard terpisah) tetap berjalan.
        Auth::guard('web')->logout();
        $request->session()->forget(['impersonator_id', 'active_tenant_id']);
        $request->session()->regenerate();

        if ($tenant !== null && $admin !== null) {
            app(ActivityLogger::class)->log(
                'impersonation.stop',
                $admin->name.' kembali ke panel platform',
                $tenant,
                tenant: $tenant,
                user: $admin,
            );
        }

        return redirect()->route('filament.admin.pages.dashboard');
    }
}
