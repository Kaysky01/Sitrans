<?php

namespace App\Filament\Admin\Resources\SubscriptionPayments\Pages;

use App\Filament\Admin\Resources\SubscriptionPayments\SubscriptionPaymentResource;
use App\Modules\Reporting\Services\ReportXlsx;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ListSubscriptionPayments extends ListRecords
{
    protected static string $resource = SubscriptionPaymentResource::class;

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
