<?php

use App\Livewire\Pos\IncomingOrders;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use App\Modules\Inventory\Services\StockLedger;
use App\Modules\Pos\Actions\AdvanceOrderFulfillmentAction;
use App\Modules\Pos\Actions\CreateOnlineOrderAction;
use App\Modules\Pos\Enums\OrderFulfillmentStatus;
use App\Modules\Pos\Enums\OrderStatus;
use App\Modules\Pos\Enums\OrderType;
use App\Modules\Tenancy\Actions\RegisterTenantAction;
use App\Support\Access\RoleDefinitions;
use App\Support\Tenant\TenantManager;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    $result = app(RegisterTenantAction::class)->execute([
        'cafe_name' => 'Kopi Antrean',
        'name' => 'Owner Antrean',
        'email' => 'owner@antrean.test',
        'password' => 'password123',
    ]);

    $this->owner = $result['owner'];
    $this->tenant = $result['tenant'];
    $this->outlet = $result['outlet'];

    app(TenantManager::class)->set($this->tenant);
});

it('shows queue position and advances an order through the incoming board', function () {
    $first = Order::factory()->forOutlet($this->outlet)->paid()->create([
        'ordered_at' => now()->subMinutes(10),
        'fulfillment_status' => OrderFulfillmentStatus::Pending,
    ]);
    $second = Order::factory()->forOutlet($this->outlet)->paid()->create([
        'ordered_at' => now()->subMinutes(2),
        'fulfillment_status' => OrderFulfillmentStatus::Pending,
    ]);

    $component = Livewire::actingAs($this->owner)
        ->test(IncomingOrders::class)
        ->assertSee('Antrian 1 dari 2')
        ->assertSee('Antrian 2 dari 2')
        ->assertSee('1 pesanan di depan');

    $component->call('accept', $first->getKey())
        ->call('process', $first->getKey())
        ->call('complete', $first->getKey())
        ->assertHasNoErrors();

    expect($first->fresh()->fulfillment_status)->toBe(OrderFulfillmentStatus::Completed)
        ->and($first->fresh()->status)->toBe(OrderStatus::Completed)
        ->and($second->fresh()->fulfillment_status)->toBe(OrderFulfillmentStatus::Pending);
});

it('blocks completing an unpaid order', function () {
    $order = Order::factory()->forOutlet($this->outlet)->create([
        'status' => OrderStatus::Open,
        'fulfillment_status' => OrderFulfillmentStatus::Pending,
    ]);

    app(AdvanceOrderFulfillmentAction::class)->execute($order, OrderFulfillmentStatus::Accepted, $this->owner);
    app(AdvanceOrderFulfillmentAction::class)->execute($order, OrderFulfillmentStatus::Processing, $this->owner);

    expect(fn () => app(AdvanceOrderFulfillmentAction::class)->execute($order, OrderFulfillmentStatus::Completed, $this->owner))
        ->toThrow(ValidationException::class);

    expect($order->fresh()->fulfillment_status)->toBe(OrderFulfillmentStatus::Processing);
});

it('removes completed orders from the active queue', function () {
    $done = Order::factory()->forOutlet($this->outlet)->paid()->create([
        'fulfillment_status' => OrderFulfillmentStatus::Completed,
    ]);
    $active = Order::factory()->forOutlet($this->outlet)->paid()->create([
        'fulfillment_status' => OrderFulfillmentStatus::Pending,
    ]);

    Livewire::actingAs($this->owner)
        ->test(IncomingOrders::class)
        ->assertSee($active->number)
        ->assertDontSee($done->number);
});

function placeOnlineOrder(object $test, array $productAttributes = [], float $quantity = 2): Order
{
    $product = Product::factory()->create([
        'tenant_id' => $test->tenant->getKey(),
        'price' => 20000,
        ...$productAttributes,
    ]);

    return app(CreateOnlineOrderAction::class)->execute($test->outlet, [
        'type' => OrderType::Takeaway,
        'customer_name' => 'Pelanggan Online',
        'payment_method' => 'cash',
        'items' => [['product_id' => $product->getKey(), 'quantity' => $quantity]],
    ]);
}

it('keeps online orders unpaid until a cashier confirms the payment', function () {
    $product = Product::factory()->create([
        'tenant_id' => $this->tenant->getKey(),
        'price' => 20000,
        'track_stock' => true,
    ]);
    $stockItem = app(StockLedger::class)->forProduct($product);
    $stockItem->update(['quantity' => 10]);

    $order = app(CreateOnlineOrderAction::class)->execute($this->outlet, [
        'type' => OrderType::Takeaway,
        'customer_name' => 'Pelanggan Online',
        'payment_method' => 'cash',
        'items' => [['product_id' => $product->getKey(), 'quantity' => 2]],
    ]);

    expect($order->status)->toBe(OrderStatus::Open)
        ->and($order->awaitsPaymentConfirmation())->toBeTrue()
        ->and($stockItem->fresh()->quantity)->toBe(10.0);

    Livewire::actingAs($this->owner)
        ->test(IncomingOrders::class)
        ->assertSee('Menunggu konfirmasi pembayaran')
        ->call('confirmPayment', $order->getKey())
        ->assertSet('toastType', 'success');

    $order->refresh();

    expect($order->status)->toBe(OrderStatus::Paid)
        ->and((float) $order->paid_total)->toBe((float) $order->grand_total)
        ->and($order->user_id)->toBe($this->owner->getKey())
        ->and($order->payments()->count())->toBe(1)
        ->and($stockItem->fresh()->quantity)->toBe(8.0);
});

it('lets the cashier record a different payment method than the customer chose', function () {
    $order = placeOnlineOrder($this);
    $other = PaymentMethod::query()
        ->where('is_active', true)
        ->whereKeyNot($order->requested_payment_method_id)
        ->firstOrFail();

    Livewire::actingAs($this->owner)
        ->test(IncomingOrders::class)
        ->set("paymentChoice.{$order->getKey()}", $other->getKey())
        ->call('confirmPayment', $order->getKey());

    expect($order->fresh()->payments()->first()->payment_method_id)->toBe($other->getKey());
});

it('lets the cashier reject an unpaid online order', function () {
    $order = placeOnlineOrder($this);

    Livewire::actingAs($this->owner)
        ->test(IncomingOrders::class)
        ->call('reject', $order->getKey())
        ->assertDontSee('#'.$order->number);

    expect($order->fresh()->status)->toBe(OrderStatus::Voided);
});

it('refuses to reject an order that is already paid', function () {
    $order = Order::factory()->forOutlet($this->outlet)->paid()->create([
        'fulfillment_status' => OrderFulfillmentStatus::Pending,
    ]);

    Livewire::actingAs($this->owner)
        ->test(IncomingOrders::class)
        ->call('reject', $order->getKey())
        ->assertSet('toastType', 'error');

    expect($order->fresh()->status)->toBe(OrderStatus::Paid);
});

it('does not let kitchen staff confirm payments', function () {
    $order = placeOnlineOrder($this);

    $kitchen = User::factory()->create(['last_active_tenant_id' => $this->tenant->getKey()]);
    $kitchen->tenants()->attach($this->tenant->getKey(), ['role' => RoleDefinitions::KITCHEN, 'is_active' => true, 'joined_at' => now()]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenant->getKey());
    $kitchen->assignRole(RoleDefinitions::KITCHEN);

    Livewire::actingAs($kitchen)
        ->test(IncomingOrders::class)
        ->assertDontSee('Konfirmasi Bayar')
        ->call('confirmPayment', $order->getKey())
        ->assertForbidden();

    expect($order->fresh()->status)->toBe(OrderStatus::Open);
});
