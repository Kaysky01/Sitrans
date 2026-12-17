<?php

namespace App\Filament\App\Resources\Products\Tables;

use App\Filament\App\Resources\Products\ProductResource;
use App\Models\Product;
use App\Support\Format;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProductsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('image_path')
                    ->label('Foto')
                    ->disk(config('uploads.disk'))
                    ->defaultImageUrl(fn (Product $record): string => $record->imageUrl())
                    ->circular()
                    ->size(46),
                TextColumn::make('name')
                    ->label('Nama Menu')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('category.name')
                    ->label('Kategori')
                    ->badge()
                    ->color('primary')
                    ->sortable(),
                TextColumn::make('price')
                    ->label('Harga')
                    ->formatStateUsing(fn ($state): string => Format::rupiah($state))
                    ->weight('semibold')
                    ->sortable(),
                TextColumn::make('unit')
                    ->label('Satuan')
                    ->formatStateUsing(fn (Product $record): string => $record->unitLabel())
                    ->toggleable(),
                ToggleColumn::make('is_sold_out')
                    ->label('Habis')
                    ->disabled(fn (Product $record): bool => ! ProductResource::canEdit($record)),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('sort_order')->orderBy('name'))
            ->reorderable(
                'sort_order',
                condition: fn (): bool => ProductResource::canCreate(),
            )
            ->reorderRecordsTriggerAction(
                fn (Action $action, bool $isReordering): Action => $action
                    ->label($isReordering ? 'Selesai Mengurutkan' : 'Urutkan (Seret-Lepas)')
                    ->button()
                    ->color($isReordering ? 'success' : 'gray')
                    ->tooltip('Klik tombol ini, lalu seret baris ke atas/bawah untuk menyusun urutan menu di kasir.'),
            )
            ->filters([
                SelectFilter::make('category')->relationship('category', 'name')->label('Kategori'),
                TernaryFilter::make('is_sold_out')->label('Habis'),
                TernaryFilter::make('is_active')->label('Aktif'),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (Product $record): bool => ProductResource::canEdit($record)),
                DeleteAction::make()
                    ->visible(fn (Product $record): bool => ProductResource::canDelete($record)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->visible(fn (): bool => ProductResource::canDeleteAny()),
                ]),
            ]);
    }
}
