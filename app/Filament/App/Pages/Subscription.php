<?php

namespace App\Filament\App\Pages;

use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Modules\Tenancy\Services\SubscriptionService;
use App\Support\Access\RoleDefinitions;
use App\Support\Format;
use App\Support\Tenant\TenantManager;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;

class Subscription extends Page
{
    protected string $view = 'filament.app.pages.subscription';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static string|\UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?string $navigationLabel = 'Langganan';

    protected static ?string $title = 'Langganan & Paket Kafe';

    protected static ?int $navigationSort = 5;

    /** Paket yang dipilih owner di halaman (jumlah bulan). */
    public int $selectedMonths = 1;

    public static function getNavigationBadge(): ?string
    {
        return 'Owner';
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $tenant = app(TenantManager::class)->current();

        if ($user === null) {
            return false;
        }

        // Pengguna tetap bisa melihat status saat langganan berakhir karena
        // middleware mengarahkan mereka ke halaman ini.
        if ($tenant !== null && ! $tenant->isActive()) {
            return true;
        }

        return $tenant !== null && $user->roleIn($tenant) === RoleDefinitions::OWNER;
    }

    public function mount(): void
    {
        $plans = $this->plans();
        $this->selectedMonths = $this->pendingRequest?->months ?? (int) (array_key_first($plans) ?? 1);
    }

    #[Computed]
    public function tenant(): ?Tenant
    {
        return app(TenantManager::class)->current();
    }

    /**
     * @return array<int, int>
     */
    #[Computed]
    public function plans(): array
    {
        return app(SubscriptionService::class)->plans();
    }

    #[Computed]
    public function pendingRequest(): ?SubscriptionPayment
    {
        $tenant = $this->tenant;

        if ($tenant === null) {
            return null;
        }

        return SubscriptionPayment::query()
            ->where('tenant_id', $tenant->getKey())
            ->pending()
            ->latest('id')
            ->first();
    }

    /**
     * @return Collection<int, SubscriptionPayment>
     */
    #[Computed]
    public function history(): Collection
    {
        $tenant = $this->tenant;

        if ($tenant === null || ! $this->isOwner()) {
            return collect();
        }

        return SubscriptionPayment::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('status', [SubscriptionPayment::STATUS_PAID, SubscriptionPayment::STATUS_CANCELLED])
            ->latest('id')
            ->limit(12)
            ->get();
    }

    public function daysLeft(): ?int
    {
        return $this->tenant?->daysLeft();
    }

    public function statusLabel(): string
    {
        $tenant = $this->tenant;

        if ($tenant === null) {
            return 'Tidak diketahui';
        }

        return match ($tenant->status) {
            Tenant::STATUS_TRIAL => $tenant->onTrial() ? 'Masa uji coba' : 'Uji coba berakhir',
            Tenant::STATUS_ACTIVE => $tenant->hasActiveSubscription() ? 'Aktif' : 'Langganan berakhir',
            Tenant::STATUS_PAST_DUE => 'Menunggu pembayaran',
            Tenant::STATUS_SUSPENDED => 'Ditangguhkan',
            default => $tenant->status,
        };
    }

    public function statusColor(): string
    {
        $tenant = $this->tenant;

        if ($tenant === null || ! $tenant->isActive()) {
            return 'danger';
        }

        return $tenant->status === Tenant::STATUS_ACTIVE ? 'success' : 'warning';
    }

    public function isOwner(): bool
    {
        $user = auth()->user();
        $tenant = $this->tenant;

        return $user !== null && $tenant !== null && $user->roleIn($tenant) === RoleDefinitions::OWNER;
    }

    /**
     * Halaman ini tetap bisa dibuka semua staf saat langganan berakhir, tetapi
     * hanya Owner yang boleh mengelola kunci API.
     */
    public function canManageApiKey(): bool
    {
        return $this->isOwner();
    }

    public function regenerateApiKey(): void
    {
        abort_unless($this->canManageApiKey(), 403);

        $tenant = $this->tenant;

        if ($tenant === null) {
            return;
        }

        $tenant->update(['api_key' => 'sk_'.Str::random(48)]);

        Notification::make()
            ->title('Kunci API diperbarui')
            ->success()
            ->send();
    }

    /**
     * Harga per bulan dari paket terpendek, dipakai untuk menghitung "Hemat %".
     */
    public function monthlyBasePrice(): float
    {
        $plans = $this->plans();

        if ($plans === []) {
            return 0;
        }

        $months = (int) array_key_first($plans);

        return $plans[$months] / max(1, $months);
    }

    public function selectPlan(int $months): void
    {
        if (array_key_exists($months, $this->plans())) {
            $this->selectedMonths = $months;
        }
    }

    /**
     * Owner mengajukan perpanjangan; admin mengonfirmasi setelah pembayaran diterima.
     */
    public function requestRenewal(): void
    {
        abort_unless($this->isOwner(), 403);

        $tenant = $this->tenant;

        if ($tenant === null) {
            return;
        }

        app(SubscriptionService::class)->requestRenewal($tenant, auth()->user(), $this->selectedMonths);

        unset($this->pendingRequest);

        Notification::make()
            ->title('Pengajuan perpanjangan terkirim')
            ->body('Selesaikan pembayaran, lalu kirim bukti ke admin lewat tombol Hubungi Admin. Masa aktif bertambah setelah admin mengonfirmasi.')
            ->success()
            ->send();
    }

    public function cancelRequest(): void
    {
        abort_unless($this->isOwner(), 403);

        $pending = $this->pendingRequest;

        if ($pending === null) {
            return;
        }

        app(SubscriptionService::class)->cancel($pending);

        unset($this->pendingRequest, $this->history);

        Notification::make()
            ->title('Pengajuan perpanjangan dibatalkan')
            ->success()
            ->send();
    }

    public function adminEmail(): ?string
    {
        $email = config('sitrans.admin_contact.email');

        return filled($email) ? (string) $email : null;
    }

    public function paymentInstructions(): string
    {
        return (string) config('sitrans.admin_contact.payment_instructions', '');
    }

    /**
     * Tautan WhatsApp ke admin dengan pesan yang sudah terisi, termasuk detail
     * pengajuan bila ada. Null bila nomor admin belum diatur.
     */
    public function whatsappUrl(): ?string
    {
        $number = preg_replace('/\D+/', '', (string) config('sitrans.admin_contact.whatsapp'));

        if ($number === null || $number === '') {
            return null;
        }

        return 'https://wa.me/'.$number.'?text='.rawurlencode($this->contactMessage());
    }

    public function emailUrl(): ?string
    {
        $email = $this->adminEmail();

        if ($email === null) {
            return null;
        }

        $subject = 'Langganan Sitrans - '.($this->tenant?->name ?? 'Kafe');

        return 'mailto:'.$email.'?subject='.rawurlencode($subject).'&body='.rawurlencode($this->contactMessage());
    }

    private function contactMessage(): string
    {
        $tenant = $this->tenant;
        $lines = [
            'Halo Admin Sitrans,',
            '',
            'Kafe: '.($tenant?->name ?? '-'),
            'Email akun: '.($tenant?->email ?? auth()->user()?->email ?? '-'),
            'Status: '.$this->statusLabel(),
        ];

        $pending = $this->pendingRequest;

        if ($pending !== null) {
            $lines[] = '';
            $lines[] = 'Saya mengajukan perpanjangan langganan:';
            $lines[] = '- Paket: '.$pending->durationLabel();
            $lines[] = '- Nominal: '.Format::rupiah($pending->amount);
            $lines[] = '- No. pengajuan: #'.$pending->getKey();
            $lines[] = '';
            $lines[] = 'Bukti pembayaran saya lampirkan. Terima kasih.';
        } else {
            $lines[] = '';
            $lines[] = 'Saya ingin bertanya tentang langganan kafe saya.';
        }

        return implode("\n", $lines);
    }
}
