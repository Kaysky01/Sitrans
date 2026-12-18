<?php

namespace App\Filament\Admin\Resources\SubscriptionPayments;

use App\Filament\Admin\Resources\SubscriptionPayments\Pages\ListSubscriptionPayments;
use App\Filament\Admin\Resources\Tenants\Tables\TenantsTable;
use App\Models\SubscriptionPayment;
use App\Modules\Tenancy\Services\SubscriptionService;
use App\Support\Format;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Riwayat dan pengajuan perpanjangan langganan seluruh kafe. Baris dibuat
 * oleh owner (pengajuan) atau oleh aksi "Tambah Waktu", jadi tidak ada form
 * buat/ubah manual — angka pendapatan tidak bisa diedit sembarangan.
 */
class SubscriptionPaymentResource extends Resource
{
    protected static ?string $model = SubscriptionPayment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Perpanjangan & Pendapatan';

    protected static ?string $modelLabel = 'pembayaran langganan';

    protected static ?string $pluralModelLabel = 'pendapatan langganan';

    protected static ?int $navigationSort = 2;

    public static function getNavigationBadge(): ?string
    {
        $pending = SubscriptionPayment::query()->pending()->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Pengajuan perpanjangan menunggu konfirmasi';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'tenant' => fn ($query) => $query->withTrashed(),
            'requester:id,name',
            'confirmer:id,name',
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Tanggal')
                    ->dateTime('d M Y, H:i')
                    ->description(fn (SubscriptionPayment $record): ?string => $record->paid_at ? 'Dibayar '.$record->paid_at->translatedFormat('d M Y') : null)
                    ->sortable(),
                TextColumn::make('tenant.name')
                    ->label('Kafe')
                    ->searchable()
                    ->weight('semibold'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => SubscriptionPayment::statusLabels()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        SubscriptionPayment::STATUS_PAID => 'success',
                        SubscriptionPayment::STATUS_PENDING => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('days')
                    ->label('Durasi')
                    ->formatStateUsing(fn (SubscriptionPayment $record): string => $record->durationLabel()),
                TextColumn::make('period_end')
                    ->label('Masa aktif')
                    ->formatStateUsing(fn (SubscriptionPayment $record): string => $record->period_start && $record->period_end
                        ? $record->period_start->translatedFormat('d M Y').' – '.$record->period_end->translatedFormat('d M Y')
                        : '—')
                    ->placeholder('—'),
                TextColumn::make('method')->label('Metode')->placeholder('—')->toggleable(),
                TextColumn::make('requester.name')->label('Diajukan oleh')->placeholder('Admin')->toggleable(),
                TextColumn::make('confirmer.name')->label('Diproses oleh')->placeholder('—')->toggleable(),
                TextColumn::make('note')->label('Catatan')->limit(40)->tooltip(fn (SubscriptionPayment $record): ?string => $record->note)->placeholder('—')->toggleable(),
                TextColumn::make('amount')
                    ->label('Nominal')
                    ->formatStateUsing(fn ($state): string => Format::rupiah($state))
                    ->alignEnd()
                    ->weight('bold')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(SubscriptionPayment::statusLabels()),
                SelectFilter::make('tenant')
                    ->label('Kafe')
                    ->relationship('tenant', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->recordActions([
                Action::make('confirm')
                    ->label('Konfirmasi')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (SubscriptionPayment $record): bool => $record->isPending())
                    ->modalHeading(fn (SubscriptionPayment $record): string => 'Konfirmasi pembayaran · '.$record->tenant?->name)
                    ->modalDescription(fn (SubscriptionPayment $record): string => 'Paket '.$record->durationLabel().'. Masa aktif kafe bertambah '.$record->days.' hari setelah dikonfirmasi.')
                    ->modalSubmitActionLabel('Konfirmasi & Aktifkan')
                    ->schema([
                        TextInput::make('amount')
                            ->label('Nominal diterima')
                            ->numeric()
                            ->minValue(0)
                            ->prefix('Rp')
                            ->default(fn (SubscriptionPayment $record): float => $record->amount)
                            ->required(),
                        Select::make('method')
                            ->label('Metode pembayaran')
                            ->options(TenantsTable::methodOptions())
                            ->default('Transfer bank')
                            ->required(),
                        Textarea::make('note')
                            ->label('Catatan')
                            ->rows(2)
                            ->maxLength(500),
                    ])
                    ->action(function (SubscriptionPayment $record, array $data): void {
                        $payment = app(SubscriptionService::class)->confirm(
                            $record,
                            auth()->user(),
                            (float) $data['amount'],
                            $data['method'] ?? null,
                            $data['note'] ?? null,
                        );

                        Notification::make()
                            ->title('Pembayaran dikonfirmasi')
                            ->body($record->tenant?->name.' aktif sampai '.$payment->period_end?->translatedFormat('d F Y').'.')
                            ->success()
                            ->send();
                    }),
                Action::make('cancel')
                    ->label('Tolak')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (SubscriptionPayment $record): bool => $record->isPending())
                    ->modalHeading(fn (SubscriptionPayment $record): string => 'Tolak pengajuan · '.$record->tenant?->name)
                    ->modalDescription('Masa aktif kafe tidak berubah. Owner menerima notifikasi beserta alasannya dan bisa mengajukan lagi.')
                    ->modalSubmitActionLabel('Tolak Pengajuan')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Alasan penolakan')
                            ->placeholder('Mis. bukti transfer belum diterima / nominal tidak sesuai')
                            ->rows(3)
                            ->maxLength(300)
                            ->required(),
                    ])
                    ->action(function (SubscriptionPayment $record, array $data): void {
                        app(SubscriptionService::class)->cancel($record, auth()->user(), $data['reason'] ?? null);

                        Notification::make()->title('Pengajuan ditolak')->body('Owner '.$record->tenant?->name.' sudah diberi tahu.')->warning()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSubscriptionPayments::route('/'),
        ];
    }
}
