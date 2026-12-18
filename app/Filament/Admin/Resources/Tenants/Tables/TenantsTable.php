<?php

namespace App\Filament\Admin\Resources\Tenants\Tables;

use App\Filament\Admin\Resources\SubscriptionPayments\SubscriptionPaymentResource;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Modules\Tenancy\Services\SubscriptionService;
use App\Support\Format;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class TenantsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->label('Kafe')->searchable()->weight('semibold'),
                TextColumn::make('slug')->label('Slug')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        Tenant::STATUS_TRIAL => 'Uji coba',
                        Tenant::STATUS_ACTIVE => 'Aktif',
                        Tenant::STATUS_PAST_DUE => 'Menunggu',
                        Tenant::STATUS_SUSPENDED => 'Ditangguhkan',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        Tenant::STATUS_ACTIVE => 'success',
                        Tenant::STATUS_TRIAL => 'warning',
                        Tenant::STATUS_PAST_DUE => 'info',
                        Tenant::STATUS_SUSPENDED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('access_ends_at')
                    ->label('Aktif sampai')
                    ->state(fn (Tenant $record): ?string => $record->accessEndsAt()?->translatedFormat('d M Y'))
                    ->placeholder('Tanpa batas')
                    ->description(fn (Tenant $record): ?string => match (true) {
                        $record->accessEndsAt() === null => null,
                        ! $record->isActive() => 'Sudah berakhir',
                        default => 'Sisa '.$record->daysLeft().' hari',
                    })
                    ->color(fn (Tenant $record): string => ! $record->isActive() ? 'danger' : (($record->daysLeft() ?? 99) <= 7 ? 'warning' : 'gray')),
                TextColumn::make('pending_requests_count')
                    ->label('Pengajuan')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => (int) $state > 0 ? 'Menunggu konfirmasi' : '—')
                    ->color(fn ($state): string => (int) $state > 0 ? 'warning' : 'gray')
                    ->url(fn (Tenant $record): ?string => (int) $record->pending_requests_count > 0
                        ? SubscriptionPaymentResource::getUrl('index', ['tab' => 'pending'])
                        : null),
                TextColumn::make('trial_ends_at')->label('Akhir uji coba')->dateTime('d M Y')->placeholder('—')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('paid_total')
                    ->label('Total dibayar')
                    ->formatStateUsing(fn ($state): string => Format::rupiah($state ?? 0))
                    ->placeholder(Format::rupiah(0))
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('users_count')->label('Pengguna')->counts('users')->alignEnd(),
                TextColumn::make('outlets_count')->label('Outlet')->counts('outlets')->alignEnd(),
                TextColumn::make('created_at')->label('Terdaftar')->dateTime('d M Y')->sortable()->toggleable(),
            ])
            ->filters([
                Filter::make('has_pending_request')
                    ->label('Ada pengajuan perpanjangan')
                    ->query(fn ($query) => $query->whereHas('subscriptionPayments', fn ($q) => $q->where('status', SubscriptionPayment::STATUS_PENDING))),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        Tenant::STATUS_TRIAL => 'Uji coba',
                        Tenant::STATUS_ACTIVE => 'Aktif',
                        Tenant::STATUS_PAST_DUE => 'Menunggu pembayaran',
                        Tenant::STATUS_SUSPENDED => 'Ditangguhkan',
                    ]),
            ])
            ->recordActions([
                Action::make('review_request')
                    ->label('Tinjau Pengajuan')
                    ->icon('heroicon-o-bell-alert')
                    ->color('warning')
                    ->button()
                    ->visible(fn (Tenant $record): bool => (int) $record->pending_requests_count > 0)
                    ->url(fn (): string => SubscriptionPaymentResource::getUrl('index', ['tab' => 'pending'])),
                ActionGroup::make([
                    Action::make('impersonate')
                        ->label('Masuk sebagai Kafe')
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->color('info')
                        ->url(fn (Tenant $record): string => route('impersonate.start', $record))
                        ->openUrlInNewTab(),
                    Action::make('activate')
                        ->label('Aktifkan')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->visible(fn (Tenant $record): bool => $record->status !== Tenant::STATUS_ACTIVE)
                        ->requiresConfirmation()
                        ->action(function (Tenant $record): void {
                            $record->update(['status' => Tenant::STATUS_ACTIVE]);

                            Notification::make()->title($record->name.' diaktifkan')->success()->send();
                        }),
                    Action::make('suspend')
                        ->label('Tangguhkan')
                        ->icon('heroicon-o-no-symbol')
                        ->color('danger')
                        ->visible(fn (Tenant $record): bool => $record->status !== Tenant::STATUS_SUSPENDED)
                        ->requiresConfirmation()
                        ->action(function (Tenant $record): void {
                            $record->update(['status' => Tenant::STATUS_SUSPENDED]);

                            Notification::make()->title($record->name.' ditangguhkan')->warning()->send();
                        }),
                    Action::make('add_time')
                        ->label('Perpanjang Langganan')
                        ->icon('heroicon-o-clock')
                        ->color('primary')
                        ->modalHeading(fn (Tenant $record): string => 'Tambah waktu langganan · '.$record->name)
                        ->modalDescription(fn (Tenant $record): string => 'Masa aktif saat ini: '.($record->accessEndsAt()?->translatedFormat('d F Y') ?? 'tanpa batas').'. Waktu tambahan disambung dari tanggal berakhir yang masih berjalan.')
                        ->modalSubmitActionLabel('Tambah Waktu')
                        ->schema([
                            Select::make('duration')
                                ->label('Durasi')
                                ->options(fn (): array => static::durationOptions())
                                ->default('1')
                                ->required()
                                ->live()
                                ->afterStateUpdated(function (?string $state, Set $set): void {
                                    $plans = app(SubscriptionService::class)->plans();
                                    $set('amount', $plans[(int) $state] ?? 0);
                                }),
                            TextInput::make('custom_days')
                                ->label('Jumlah hari')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->maxValue(3650)
                                ->required(fn (Get $get): bool => $get('duration') === 'custom')
                                ->visible(fn (Get $get): bool => $get('duration') === 'custom'),
                            TextInput::make('amount')
                                ->label('Nominal diterima')
                                ->numeric()
                                ->minValue(0)
                                ->prefix('Rp')
                                ->default(fn (): int => app(SubscriptionService::class)->plans()[1] ?? 0)
                                ->helperText('Isi 0 untuk bonus / kompensasi tanpa pembayaran.')
                                ->required(),
                            Select::make('method')
                                ->label('Metode pembayaran')
                                ->options(static::methodOptions())
                                ->default('Transfer bank'),
                            Textarea::make('note')
                                ->label('Catatan')
                                ->rows(2)
                                ->maxLength(500),
                        ])
                        ->action(function (Tenant $record, array $data): void {
                            $service = app(SubscriptionService::class);
                            $isCustom = $data['duration'] === 'custom';
                            $months = $isCustom ? null : (int) $data['duration'];
                            $days = $isCustom ? (int) $data['custom_days'] : $service->daysFor((int) $months);

                            $payment = $service->extend(
                                $record,
                                $days,
                                auth()->user(),
                                (float) $data['amount'],
                                $months,
                                $data['method'] ?? null,
                                $data['note'] ?? null,
                            );

                            Notification::make()
                                ->title('Langganan '.$record->name.' aktif sampai '.$payment->period_end?->translatedFormat('d F Y'))
                                ->success()
                                ->send();
                        }),
                    Action::make('extend')
                        ->label('Perpanjang Uji Coba')
                        ->icon('heroicon-o-calendar-days')
                        ->action(function (Tenant $record): void {
                            $start = $record->trial_ends_at !== null && $record->trial_ends_at->isFuture()
                                ? $record->trial_ends_at
                                : now();

                            $record->update([
                                'status' => Tenant::STATUS_TRIAL,
                                'trial_ends_at' => $start->addDays(config('sitrans.trial_days')),
                            ]);

                            Notification::make()
                                ->title('Uji coba '.$record->name.' diperpanjang')
                                ->success()
                                ->send();
                        }),
                    EditAction::make(),
                    DeleteAction::make(),
                ])
                    ->label('Kelola')
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->button()
                    ->color('gray'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * @return array<string, string>
     */
    public static function durationOptions(): array
    {
        $options = [];

        foreach (app(SubscriptionService::class)->plans() as $months => $price) {
            $options[(string) $months] = $months.' bulan · '.Format::rupiah($price);
        }

        return $options + ['custom' => 'Jumlah hari lain…'];
    }

    /**
     * @return array<string, string>
     */
    public static function methodOptions(): array
    {
        return [
            'Transfer bank' => 'Transfer bank',
            'QRIS' => 'QRIS',
            'Tunai' => 'Tunai',
            'Bonus' => 'Bonus / kompensasi',
        ];
    }
}
