<?php

namespace App\Modules\Tenancy\Services;

use App\Filament\Admin\Resources\SubscriptionPayments\SubscriptionPaymentResource;
use App\Filament\App\Pages\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Support\Access\RoleDefinitions;
use App\Support\Format;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Notifikasi lonceng (database) untuk alur perpanjangan langganan:
 * - owner mengajukan  -> semua super admin diberi tahu;
 * - admin konfirmasi  -> owner kafe diberi tahu masa aktif barunya;
 * - admin menolak     -> owner kafe diberi tahu beserta alasannya.
 *
 * Kegagalan mengirim notifikasi tidak boleh menggagalkan transaksi langganan.
 */
final class SubscriptionNotifier
{
    public function requested(SubscriptionPayment $payment): void
    {
        $admins = User::query()->where('is_super_admin', true)->get();

        $this->send($admins, fn (): Notification => Notification::make()
            ->title('Pengajuan perpanjangan baru')
            ->body(($payment->tenant?->name ?? 'Kafe').' mengajukan paket '.$payment->durationLabel().' · '.Format::rupiah($payment->amount).'.')
            ->icon('heroicon-o-arrow-path')
            ->warning()
            ->actions([
                Action::make('review')
                    ->label('Tinjau pengajuan')
                    ->url($this->adminUrl())
                    ->markAsRead(),
            ]));
    }

    public function confirmed(SubscriptionPayment $payment): void
    {
        $this->send($this->owners($payment), fn (): Notification => Notification::make()
            ->title('Perpanjangan langganan disetujui')
            ->body('Paket '.$payment->durationLabel().' sudah aktif. Langganan berlaku sampai '.$payment->period_end?->translatedFormat('d F Y').'.')
            ->success()
            ->actions([
                Action::make('view')
                    ->label('Lihat langganan')
                    ->url($this->ownerUrl())
                    ->markAsRead(),
            ]));
    }

    public function rejected(SubscriptionPayment $payment, ?string $reason): void
    {
        $body = 'Pengajuan paket '.$payment->durationLabel().' ('.Format::rupiah($payment->amount).') ditolak admin.';

        if (filled($reason)) {
            $body .= ' Alasan: '.$reason;
        }

        $this->send($this->owners($payment), fn (): Notification => Notification::make()
            ->title('Pengajuan perpanjangan ditolak')
            ->body($body.' Silakan hubungi admin atau ajukan ulang.')
            ->danger()
            ->actions([
                Action::make('view')
                    ->label('Buka halaman langganan')
                    ->url($this->ownerUrl())
                    ->markAsRead(),
            ]));
    }

    /**
     * @return Collection<int, User>
     */
    private function owners(SubscriptionPayment $payment): Collection
    {
        return User::query()
            ->whereHas('tenants', fn ($query) => $query
                ->whereKey($payment->tenant_id)
                ->where('tenant_user.is_active', true)
                ->where('tenant_user.role', RoleDefinitions::OWNER))
            ->get();
    }

    /**
     * @param  Collection<int, User>  $recipients
     * @param  callable(): Notification  $build
     */
    private function send(Collection $recipients, callable $build): void
    {
        if ($recipients->isEmpty()) {
            return;
        }

        try {
            $build()->sendToDatabase($recipients);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function adminUrl(): ?string
    {
        try {
            return SubscriptionPaymentResource::getUrl('index', ['tab' => 'pending'], panel: 'admin');
        } catch (Throwable) {
            return null;
        }
    }

    private function ownerUrl(): ?string
    {
        try {
            return Subscription::getUrl(panel: 'app');
        } catch (Throwable) {
            return null;
        }
    }
}
