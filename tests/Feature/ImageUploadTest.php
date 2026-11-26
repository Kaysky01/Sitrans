<?php

use App\Models\Product;
use App\Modules\Tenancy\Actions\RegisterTenantAction;
use App\Support\Tenant\TenantManager;
use App\Support\Uploads\ImageUpload;
use Illuminate\Support\Facades\Storage;

it('describes the accepted formats and maximum upload size', function () {
    config([
        'uploads.max_size_kb' => 2048,
        'uploads.resize.width' => 1200,
    ]);

    expect(ImageUpload::helperText())
        ->toContain('JPG, PNG, atau WEBP')
        ->toContain('Maksimal 2 MB')
        ->toContain('1200 px');
});

it('builds image urls from the central upload disk', function () {
    config(['uploads.disk' => 'public']);

    $product = Product::factory()->make(['image_path' => 'products/kopi-susu.jpg']);

    expect($product->imageUrl())->toContain('/storage/products/kopi-susu.jpg');
});

it('shows a neutral placeholder instead of guessing a photo from the menu name', function () {
    $product = Product::factory()->make(['name' => 'Matcha Latte', 'image_path' => null]);

    expect($product->imageUrl())
        ->toBe(ImageUpload::placeholderUrl())
        ->not->toContain('matcha');
});

it('keeps a photo file that is still used by another product when one product changes its photo', function () {
    Storage::fake('public');
    config(['uploads.disk' => 'public']);

    $tenant = app(RegisterTenantAction::class)->execute([
        'cafe_name' => 'Kopi Foto',
        'name' => 'Owner Foto',
        'email' => 'owner@foto.test',
        'password' => 'password123',
    ])['tenant'];
    app(TenantManager::class)->set($tenant);

    Storage::disk('public')->put('products/shared.jpg', 'shared');
    Storage::disk('public')->put('products/new.jpg', 'new');

    $first = Product::factory()->create(['tenant_id' => $tenant->getKey(), 'image_path' => 'products/shared.jpg']);
    $second = Product::factory()->create(['tenant_id' => $tenant->getKey(), 'image_path' => 'products/shared.jpg']);

    $first->update(['image_path' => 'products/new.jpg']);
    Storage::disk('public')->assertExists('products/shared.jpg');

    $second->forceDelete();
    Storage::disk('public')->assertMissing('products/shared.jpg');
    Storage::disk('public')->assertExists('products/new.jpg');
});

it('deletes the old photo file once nothing references it anymore', function () {
    Storage::fake('public');
    config(['uploads.disk' => 'public']);

    $tenant = app(RegisterTenantAction::class)->execute([
        'cafe_name' => 'Kopi Ganti',
        'name' => 'Owner Ganti',
        'email' => 'owner@ganti.test',
        'password' => 'password123',
    ])['tenant'];
    app(TenantManager::class)->set($tenant);

    Storage::disk('public')->put('products/old.jpg', 'old');
    Storage::disk('public')->put('products/fresh.jpg', 'fresh');

    $product = Product::factory()->create(['tenant_id' => $tenant->getKey(), 'image_path' => 'products/old.jpg']);
    $product->update(['image_path' => 'products/fresh.jpg']);

    Storage::disk('public')->assertMissing('products/old.jpg');
    Storage::disk('public')->assertExists('products/fresh.jpg');
});

it('shows validation messages in Indonesian', function () {
    app()->setLocale('id');

    $message = validator(['nama' => ''], ['nama' => 'required'], [], ['nama' => 'nama pelanggan'])
        ->errors()
        ->first('nama');

    expect($message)->toBe('Nama pelanggan wajib diisi.');
});

it('stores only a relative path in the database', function () {
    config(['uploads.disk' => 'public']);

    $product = Product::factory()->make(['image_path' => 'products/kopi-susu.jpg']);

    expect($product->getAttribute('image_path'))->toBe('products/kopi-susu.jpg')
        ->and($product->getAttribute('image_path'))->not->toContain('http');
});
