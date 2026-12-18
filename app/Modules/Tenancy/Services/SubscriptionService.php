<?php

namespace App\Modules\Tenancy\Services;

use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Pos\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya tempat yang mengubah masa aktif langganan kafe.
 *
 * - Owner mengajukan perpanjangan (pending) dari halaman Langganan.
 * - Super admin mengonfirmasi pengajuan atau menambah waktu langsung; setiap
 *   perpanjangan tercatat sebagai baris `paid` sehingga pendapatan platform
 *   dihitung dari data nyata.
 *
 * Masa baru selalu disambung dari tanggal berakhir yang masih berjalan, jadi
 * perpanjangan lebih awal tidak menghanguskan sisa hari.
 */
final class SubscriptionService
{
    /**
     * @return array<int, int> jumlah bulan => harga
     */
    public function plans(): array
    {
        $plans = array_map('intval', (array) config('sitrans.plans', []));
        ksort($plans);

        return $plans;
    }

    public function priceFor(int $months): int
    {
        $plans = $this->plans();

        if (! array_key_exists($months, $plans)) {
            throw ValidationException::withMessages(['months' => 'Paket langganan tidak tersedia.']);
        }

        return $plans[$months];
    }

    public function daysFor(int $months): int
    {
        return $months * (int) config('sitrans.days_per_month', 30);
    }

    /**
     * Owner mengajukan perpanjangan. Pengajuan yang masih menunggu diperbarui,
     * bukan digandakan, supaya admin tidak menerima dua tagihan.
     */
    public function requestRenewal(Tenant $tenant, User $requester, int $months, ?string $note = null): SubscriptionPayment
    {
        $amount = $this->priceFor($months);

        $payment = DB::transaction(function () use ($tenant, $requester, $months, $note, $amount): SubscriptionPayment {
            $pending = SubscriptionPayment::query()
                ->where('tenant_id', $tenant->getKey())
                ->pending()
                ->lockForUpdate()
                ->first();

            $attributes = [
                'months' => $months,
                'days' => $this->daysFor($months),
                'amount' => $amount,
                'note' => $note,
                'requested_by' => $requester->getKey(),
            ];

            if ($pending !== null) {
                $pending->update($attributes);

                return $pending;
            }

            return SubscriptionPayment::create($attributes + [
                'tenant_id' => $tenant->getKey(),
                'status' => SubscriptionPayment::STATUS_PENDING,
            ]);
        });

        app(SubscriptionNotifier::class)->requested($payment->load('tenant'));

        return $payment;
    }

    /**
     * Batalkan pengajuan. Bila $rejectedBy diisi, artinya super admin yang
     * menolak: alasan disimpan dan owner diberi tahu.
     */
    public function cancel(SubscriptionPayment $payment, ?User $rejectedBy = null, ?string $reason = null): void
    {
        $reason = filled($reason) ? trim((string) $reason) : null;

        DB::transaction(function () use ($payment, $rejectedBy, $reason): void {
            $fresh = SubscriptionPayment::query()->lockForUpdate()->findOrFail($payment->getKey());

            if (! $fresh->isPending()) {
                throw ValidationException::withMessages(['payment' => 'Hanya pengajuan yang masih menunggu yang bisa dibatalkan.']);
            }

            $attributes = ['status' => SubscriptionPayment::STATUS_CANCELLED];

            if ($rejectedBy !== null) {
                $attributes['confirmed_by'] = $rejectedBy->getKey();
                $attributes['note'] = 'Ditolak admin'.($reason !== null ? ': '.$reason : '.');
            }

            $fresh->update($attributes);
        });

        $payment->refresh();

        if ($rejectedBy !== null) {
            app(SubscriptionNotifier::class)->rejected($payment, $reason);
        }
    }

    /**
     * Super admin mengonfirmasi pengajuan owner setelah pembayaran diterima.
     */
    public function confirm(SubscriptionPayment $payment, User $admin, ?float $amount = null, ?string $method = null, ?string $note = null): SubscriptionPayment
    {
        $confirmed = DB::transaction(function () use ($payment, $admin, $amount, $method, $note): SubscriptionPayment {
            $fresh = SubscriptionPayment::query()->lockForUpdate()->findOrFail($payment->getKey());

            if (! $fresh->isPending()) {
                throw ValidationException::withMessages(['payment' => 'Pengajuan ini sudah diproses sebelumnya.']);
            }

            $tenant = Tenant::query()->lockForUpdate()->findOrFail($fresh->tenant_id);
            [$start, $end] = $this->nextPeriod($tenant, $fresh->days);

            $fresh->update([
                'status' => SubscriptionPayment::STATUS_PAID,
                'amount' => Money::round($amount ?? $fresh->amount),
                'method' => $method ?? $fresh->method,
                'note' => filled($note) ? $note : $fresh->note,
                'confirmed_by' => $admin->getKey(),
                'period_start' => $start,
                'period_end' => $end,
                'paid_at' => now(),
            ]);

            $this->activateUntil($tenant, $end);

            return $fresh;
        });

        app(SubscriptionNotifier::class)->confirmed($confirmed);

        return $confirmed;
    }

    /**
     * Super admin menambah waktu langsung (mis. pembayaran di luar aplikasi
     * atau bonus). Nominal 0 tetap tercatat agar riwayatnya jelas.
     */
    public function extend(Tenant $tenant, int $days, User $admin, float $amount = 0, ?int $months = null, ?string $method = null, ?string $note = null): SubscriptionPayment
    {
        if ($days < 1) {
            throw ValidationException::withMessages(['days' => 'Tambahan waktu minimal 1 hari.']);
        }

        if ($amount < 0) {
            throw ValidationException::withMessages(['amount' => 'Nominal tidak boleh negatif.']);
        }

        $payment = DB::transaction(function () use ($tenant, $days, $admin, $amount, $months, $method, $note): SubscriptionPayment {
            $locked = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            [$start, $end] = $this->nextPeriod($locked, $days);

            $payment = SubscriptionPayment::create([
                'tenant_id' => $locked->getKey(),
                'status' => SubscriptionPayment::STATUS_PAID,
                'months' => $months,
                'days' => $days,
                'amount' => Money::round($amount),
                'method' => $method,
                'note' => $note,
                'confirmed_by' => $admin->getKey(),
                'period_start' => $start,
                'period_end' => $end,
                'paid_at' => now(),
            ]);

            $this->activateUntil($locked, $end);
            $tenant->refresh();

            return $payment;
        });

        app(SubscriptionNotifier::class)->confirmed($payment);

        return $payment;
    }

    public function revenueBetween(CarbonInterface $from, CarbonInterface $to): float
    {
        return round((float) SubscriptionPayment::query()
            ->paid()
            ->whereBetween('paid_at', [$from, $to])
            ->sum('amount'), 2);
    }

    public function totalRevenue(): float
    {
        return round((float) SubscriptionPayment::query()->paid()->sum('amount'), 2);
    }

    /**
     * Masa baru disambung dari akhir masa yang masih berjalan; bila sudah
     * lewat, ditangguhkan, atau langganan lama tanpa batas, mulai dari sekarang.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function nextPeriod(Tenant $tenant, int $days): array
    {
        $now = CarbonImmutable::now();
        $currentEnd = $tenant->status === Tenant::STATUS_SUSPENDED ? null : $tenant->accessEndsAt();

        $start = $currentEnd !== null && $currentEnd->isFuture()
            ? CarbonImmutable::instance($currentEnd)
            : $now;

        return [$start, $start->addDays($days)];
    }

    private function activateUntil(Tenant $tenant, CarbonInterface $end): void
    {
        $tenant->update([
            'status' => Tenant::STATUS_ACTIVE,
            'subscription_ends_at' => $end,
        ]);
    }
}
