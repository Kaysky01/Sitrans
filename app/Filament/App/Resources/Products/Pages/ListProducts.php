<?php

namespace App\Filament\App\Resources\Products\Pages;

use App\Filament\App\Resources\Products\ProductResource;
use App\Modules\Catalog\Services\ProductCsv;
use App\Support\Export\CsvCell;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Tambah, impor, dan ekspor hanya untuk role yang dapat mengelola menu.
            ...(ProductResource::canCreate() ? [CreateAction::make()->label('Tambah Menu')] : []),
            Action::make('import')
                ->label('Impor CSV')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('menu.manage') ?? false)
                ->authorize(fn (): bool => auth()->user()?->can('menu.manage') ?? false)
                ->form([
                    FileUpload::make('file')
                        ->label('Berkas CSV')
                        ->disk('local')
                        ->directory('imports')
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel'])
                        ->maxSize(1024)
                        ->helperText('Kolom: name, sku, category, price, cost, is_active, track_stock.')
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $path = Storage::disk('local')->path($data['file']);

                    try {
                        $stats = app(ProductCsv::class)->import($path);
                    } catch (ValidationException $exception) {
                        Notification::make()
                            ->title('Impor dibatalkan')
                            ->body(collect($exception->errors())->flatten()->first() ?? 'Berkas CSV tidak valid.')
                            ->danger()
                            ->send();

                        return;
                    } finally {
                        // Berkas sementara selalu dihapus, termasuk saat impor gagal.
                        Storage::disk('local')->delete($data['file']);
                    }

                    Notification::make()
                        ->title('Impor selesai')
                        ->body("{$stats['created']} baru, {$stats['updated']} diperbarui, {$stats['skipped']} dilewati.")
                        ->success()
                        ->send();
                }),
            // Ekspor memuat HPP (harga modal), jadi hanya untuk pengelola menu.
            Action::make('export')
                ->label('Ekspor CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('menu.manage') ?? false)
                ->authorize(fn (): bool => auth()->user()?->can('menu.manage') ?? false)
                ->action(function (): StreamedResponse {
                    $rows = app(ProductCsv::class)->rows();

                    return response()->streamDownload(function () use ($rows): void {
                        $handle = fopen('php://output', 'w');

                        fwrite($handle, "\xEF\xBB\xBF");

                        foreach ($rows as $row) {
                            fputcsv($handle, CsvCell::row($row));
                        }

                        fclose($handle);
                    }, 'produk-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
                }),
        ];
    }
}
