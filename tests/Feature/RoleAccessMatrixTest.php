<?php

use App\Filament\App\Pages\Subscription;
use App\Filament\App\Resources\Products\Pages\ListProducts;
use App\Livewire\Pos\Cashier;
use App\Livewire\Pos\IncomingOrders;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Tenancy\Actions\RegisterTenantAction;
use App\Support\Access\RoleDefinitions;
use App\Support\Tenant\TenantManager;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * Matriks akses: setiap peran staf mencoba membuka setiap halaman back office
 * dan kasir. Halaman yang tidak sesuai perannya harus ditolak (403/404),
 * halaman yang sesuai harus bisa dibuka.
 */

beforeEach(function () {
    $result = app(RegisterTenantAction::class)->execute([
        'cafe_name' => 'Kopi Matriks',
        'name' => 'Owner Matriks',
        'email' => 'owner@matriks.test',
        'password' => 'password123',
    ]);

    $this->owner = $result['owner'];
    $this->tenant = $result['tenant'];
    $this->outlet = $result['outlet'];

    app(TenantManager::class)->set($this->tenant);
});

function matrixStaff(string $role): User
{
    $tenant = test()->tenant;

    $user = User::factory()->create(['last_active_tenant_id' => $tenant->getKey()]);
    $user->tenants()->attach($tenant->getKey(), ['role' => $role, 'is_active' => true, 'joined_at' => now()]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->getKey());
    $user->assignRole($role);

    return $user;
}

/**
 * @return array<string, string>
 */
function matrixUrls(): array
{
    $tenantId = test()->tenant->getKey();
    $product = Product::factory()->create(['tenant_id' => $tenantId]);
    $order = Order::factory()->forOutlet(test()->outlet)->paid()->create();
    $method = PaymentMethod::query()->firstOrFail();
    $outlet = Outlet::query()->firstOrFail();

    return [
        'dashboard' => '/app',
        'orders' => '/app/orders',
        'incoming' => '/app/incoming-orders',
        'pos-page' => '/app/pos',
        'pos' => '/pos',
        'receipt' => "/orders/{$order->getKey()}/receipt",
        'products' => '/app/products',
        'products.create' => '/app/products/create',
        'products.edit' => "/app/products/{$product->getKey()}/edit",
        'categories' => '/app/categories',
        'categories.create' => '/app/categories/create',
        'modifier-groups' => '/app/modifier-groups',
        'modifier-groups.create' => '/app/modifier-groups/create',
        'bundles' => '/app/bundles',
        'bundles.create' => '/app/bundles/create',
        'stock-items' => '/app/stock-items',
        'outlets' => '/app/outlets',
        'outlets.edit' => "/app/outlets/{$outlet->getKey()}/edit",
        'payment-methods' => '/app/payment-methods',
        'payment-methods.edit' => "/app/payment-methods/{$method->getKey()}/edit",
        'users' => '/app/users',
        'users.create' => '/app/users/create',
        'activity-logs' => '/app/activity-logs',
        'sales-report' => '/app/sales-report',
        'tax-report' => '/app/tax-report',
        'settings' => '/app/manage-settings',
        'subscription' => '/app/subscription',
    ];
}

dataset('role access', [
    'kasir' => [RoleDefinitions::CASHIER, [
        'dashboard', 'orders', 'incoming', 'pos-page', 'pos', 'receipt',
        'products', 'categories', 'modifier-groups', 'bundles',
    ]],
    'dapur' => [RoleDefinitions::KITCHEN, [
        'dashboard', 'orders', 'incoming', 'receipt',
    ]],
    'supervisor' => [RoleDefinitions::MANAGER, [
        'dashboard', 'orders', 'incoming', 'pos-page', 'pos', 'receipt',
        'products', 'products.create', 'products.edit',
        'categories', 'categories.create', 'modifier-groups', 'modifier-groups.create',
        'bundles', 'bundles.create', 'stock-items', 'outlets', 'outlets.edit',
        'activity-logs', 'sales-report', 'tax-report', 'settings',
    ]],
]);

it('only opens the pages that belong to the staff role', function (string $role, array $allowed) {
    $urls = matrixUrls();
    $user = matrixStaff($role);

    $leaks = [];
    $blocked = [];

    foreach ($urls as $key => $url) {
        $status = $this->actingAs($user)->get($url)->getStatusCode();
        $isAllowed = in_array($key, $allowed, true);

        // /app/pos sengaja mengarahkan (302) ke layar kasir /pos.
        if ($key === 'pos-page' && $status === 302) {
            $status = 200;
        }

        if ($isAllowed && $status !== 200) {
            $blocked[] = "{$key} ({$url}) => {$status}";
        }

        if (! $isAllowed && ! in_array($status, [403, 404], true)) {
            $leaks[] = "{$key} ({$url}) => {$status}";
        }
    }

    expect($leaks)->toBe([], 'Halaman bocor untuk peran '.$role)
        ->and($blocked)->toBe([], 'Halaman yang seharusnya boleh malah ditolak untuk peran '.$role);
})->with('role access');

it('lets the owner open every page', function () {
    $urls = matrixUrls();
    $failed = [];

    foreach ($urls as $key => $url) {
        $status = $this->actingAs($this->owner)->get($url)->getStatusCode();

        if ($status !== 200 && ! ($key === 'pos-page' && $status === 302)) {
            $failed[] = "{$key} ({$url}) => {$status}";
        }
    }

    expect($failed)->toBe([]);
});

it('blocks the cashier screen as soon as the staff role is downgraded, even with the page still open', function () {
    $user = matrixStaff(RoleDefinitions::CASHIER);
    $component = Livewire::actingAs($user)->test(Cashier::class);

    $user->tenants()->updateExistingPivot($this->tenant->getKey(), ['role' => RoleDefinitions::KITCHEN]);
    $user->syncRoles([RoleDefinitions::KITCHEN]);
    $user->unsetRelation('roles')->unsetRelation('permissions');

    $component->call('newOrder')->assertForbidden();
});

it('blocks the incoming orders board once order access is removed', function () {
    $user = matrixStaff(RoleDefinitions::KITCHEN);
    $component = Livewire::actingAs($user)->test(IncomingOrders::class);

    $user->syncRoles([]);
    $user->unsetRelation('roles')->unsetRelation('permissions');

    $component->call('setFilter', 'pending')->assertForbidden();
});

it('hides the menu CSV export (which contains cost prices) from cashiers', function () {
    $cashier = matrixStaff(RoleDefinitions::CASHIER);

    Livewire::actingAs($cashier)
        ->test(ListProducts::class)
        ->assertActionHidden('export');

    Livewire::actingAs($this->owner)
        ->test(ListProducts::class)
        ->assertActionVisible('export');
});

it('does not let a cashier toggle the sold-out flag of a menu item', function () {
    $product = Product::factory()->create(['tenant_id' => $this->tenant->getKey(), 'is_sold_out' => false]);
    $cashier = matrixStaff(RoleDefinitions::CASHIER);

    Livewire::actingAs($cashier)
        ->test(ListProducts::class)
        ->call('updateTableColumnState', 'is_sold_out', (string) $product->getKey(), true);

    expect($product->fresh()->is_sold_out)->toBeFalse();
});

it('only lets the owner see and regenerate the API key, even when the subscription has ended', function () {
    $this->tenant->forceFill(['status' => Tenant::STATUS_TRIAL, 'trial_ends_at' => now()->subDay()])->save();
    $originalKey = $this->tenant->fresh()->api_key;
    $manager = matrixStaff(RoleDefinitions::MANAGER);

    Livewire::actingAs($manager)
        ->test(Subscription::class)
        ->assertDontSee($originalKey)
        ->call('regenerateApiKey')
        ->assertForbidden();

    expect($this->tenant->fresh()->api_key)->toBe($originalKey);
});

it('repairs staff whose permission role drifted from their membership role', function () {
    $user = matrixStaff(RoleDefinitions::CASHIER);

    // Simulasikan data lama yang tidak sinkron: label Kasir, tetapi peran spatie Supervisor.
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenant->getKey());
    $user->syncRoles([RoleDefinitions::MANAGER]);

    $this->artisan('sitrans:sync-permissions')->assertSuccessful();

    app(TenantManager::class)->set($this->tenant);
    $user = $user->fresh();

    expect($user->roles()->pluck('name')->all())->toBe([RoleDefinitions::CASHIER])
        ->and($user->can('reports.view'))->toBeFalse();
});
