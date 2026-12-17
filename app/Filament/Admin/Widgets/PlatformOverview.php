<?php

namespace App\Filament\Admin\Widgets;

use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Modules\Tenancy\Services\SubscriptionService;
use App\Support\Format;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

class PlatformOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected function getColumns(): int
    {
        return 3;
    }

    protected function getStats(): array
    {
        $service = app(SubscriptionService::class);

        $thisMonth = $service->revenueBetween(now()->startOfMonth(), now());
        $lastMonth = $service->revenueBetween(now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth());
        $total = $service->totalRevenue();
        $pending = SubscriptionPayment::query()->pending()->count();
        $pendingAmount = (float) SubscriptionPayment::query()->pending()->sum('amount');

        $totalTenants = Tenant::query()->count();
        $active = Tenant::query()
            ->where('status', Tenant::STATUS_ACTIVE)
            ->where(fn (Builder $query) => $query->whereNull('subscription_ends_at')->orWhere('subscription_ends_at', '>', now()))
            ->count();
        $activeExpiring = Tenant::query()
            ->where('status', Tenant::STATUS_ACTIVE)
            ->whereBetween('subscription_ends_at', [now(), now()->addDays(7)])
            ->count();
        $trial = Tenant::query()
            ->where('status', Tenant::STATUS_TRIAL)
            ->where('trial_ends_at', '>', now())
            ->count();
        $trialExpiring = Tenant::query()
            ->where('status', Tenant::STATUS_TRIAL)
            ->whereBetween('trial_ends_at', [now(), now()->addDays(3)])
            ->count();
        $suspended = Tenant::query()->where('status', Tenant::STATUS_SUSPENDED)->count();

        $growth = $lastMonth > 0 ? (($thisMonth - $lastMonth) / $lastMonth) * 100 : null;

        return [
            Stat::make('Pendapatan Bulan Ini', Format::rupiah($thisMonth))
                ->description($growth === null
                    ? 'Bulan lalu '.Format::rupiah($lastMonth)
                    : ($growth >= 0 ? 'Naik ' : 'Turun ').number_format(abs($growth), 1, ',', '.').'% dari bulan lalu')
                ->descriptionIcon($growth !== null && $growth < 0 ? 'heroicon-m-arrow-trending-down' : 'heroicon-m-arrow-trending-up')
                ->color($growth !== null && $growth < 0 ? 'danger' : 'success'),
            Stat::make('Total Pendapatan', Format::rupiah($total))
                ->description('Seluruh pembayaran langganan yang dikonfirmasi')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('primary'),
            Stat::make('Menunggu Konfirmasi', (string) $pending)
                ->description($pending > 0 ? 'Potensi '.Format::rupiah($pendingAmount) : 'Tidak ada pengajuan baru')
                ->descriptionIcon('heroicon-m-inbox-arrow-down')
                ->color($pending > 0 ? 'warning' : 'gray'),
            Stat::make('Kafe Berlangganan', $active.' / '.$totalTenants)
                ->description($activeExpiring > 0 ? $activeExpiring.' berakhir dalam 7 hari' : 'Langganan aktif dari total kafe')
                ->descriptionIcon('heroicon-m-check-badge')
                ->color($activeExpiring > 0 ? 'warning' : 'success'),
            Stat::make('Masa Uji Coba', (string) $trial)
                ->description($trialExpiring > 0 ? $trialExpiring.' berakhir dalam 3 hari' : 'Masa percobaan '.config('sitrans.trial_days').' hari')
                ->descriptionIcon('heroicon-m-clock')
                ->color('warning'),
            Stat::make('Ditangguhkan', (string) $suspended)
                ->description($suspended > 0 ? 'Perlu tindak lanjut tagihan' : 'Semua akun aktif normal')
                ->descriptionIcon('heroicon-m-shield-exclamation')
                ->color($suspended > 0 ? 'danger' : 'gray'),
        ];
    }
}
