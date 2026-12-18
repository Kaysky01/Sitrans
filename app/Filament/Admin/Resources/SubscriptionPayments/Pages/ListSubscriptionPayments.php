<?php

namespace App\Filament\Admin\Resources\SubscriptionPayments\Pages;

use App\Filament\Admin\Resources\SubscriptionPayments\SubscriptionPaymentResource;
use App\Models\SubscriptionPayment;
use App\Modules\Reporting\Services\ReportXlsx;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ListSubscriptionPayments extends ListRecords
{
    protected static string $resource = SubscriptionPaymentResource::class;

    /**
     * Antrean persetujuan dipisah dari riwayat pendapatan supaya pengajuan
     * owner yang menunggu langsung terlihat.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $pending = SubscriptionPayment::query()->pending()->count();

        return [
            'pending' => Tab::make('Menunggu Konfirmasi')
                ->icon('heroicon-o-clock')
                ->badge($pending > 0 ? $pending : null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', SubscriptionPayment::STATUS_PENDING)),
            'paid' => Tab::make('Lunas')
                ->icon('heroicon-o-check-circle')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', SubscriptionPayment::STATUS_PAID)),
            'cancelled' => Tab::make('Ditolak / Dibatalkan')
                ->icon('heroicon-o-x-circle')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', SubscriptionPayment::STATUS_CANCELLED)),
            'all' => Tab::make('Semua'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return SubscriptionPayment::query()->pending()->exists() ? 'pending' : 'all';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportExcel')
                ->label('Unduh Excel')
                ->icon(Heroicon::OutlinedTableCells)
                ->modalHeading('Unduh laporan pendapatan langganan')
                ->modalSubmitActionLabel('Unduh')
                ->schema([
                    DatePicker::make('from')
                        ->label('Dari tanggal')
                        ->default(now()->startOfMonth())
                        ->required(),
                    DatePicker::make('to')
                        ->label('Sampai tanggal')
                        ->default(now())
                        ->afterOrEqual('from')
                        ->required(),
                ])
                ->action(function (array $data): BinaryFileResponse {
                    $from = CarbonImmutable::parse($data['from'])->startOfDay();
                    $to = CarbonImmutable::parse($data['to'])->endOfDay();

                    return app(ReportXlsx::class)
                        ->subscriptions($from, $to)
                        ->download('pendapatan-langganan-'.$from->toDateString().'-'.$to->toDateString().'.xlsx');
                }),
        ];
    }
}
