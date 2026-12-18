<?php

use App\Filament\Admin\Resources\SubscriptionPayments\Pages\ListSubscriptionPayments;
use App\Filament\Admin\Resources\Tenants\Pages\ListTenants;
use App\Filament\Admin\Widgets\PlatformOverview;
use App\Filament\App\Pages\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Tenancy\Actions\RegisterTenantAction;
use App\Modules\Tenancy\Services\SubscriptionService;
use App\Support\Access\RoleDefinitions;
use App\Support\Tenant\TenantManager;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    config([
        'sitrans.plans' => [1 => 149000, 3 => 399000, 6 => 749000, 12 => 1399000],
        'sitrans.days_per_month' => 30,
    ]);

    $this->superAdmin = User::factory()->superAdmin()->create();

    $result = app(RegisterTenantAction::class)->execute([
        'cafe_name' => 'Kopi Langganan',
        'name' => 'Owner Langganan',
        'email' => 'owner@langganan.test',
        'password' => 'password123',
    ]);

    $this->tenant = $result['tenant'];
    $this->owner = $result['owner'];
});

function billingStaff(string $role): User
{
    $tenant = test()->tenant;
    $user = User::factory()->create(['last_active_tenant_id' => $tenant->getKey()]);
    $user->tenants()->attach($tenant->getKey(), ['role' => $role, 'is_active' => true, 'joined_at' => now()]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->getKey());
    $user->assignRole($role);

    return $user;
}

it('starts a new paid period today when access has already ended', function () {
    $this->freezeSecond();
    $this->tenant->update(['status' => Tenant::STATUS_TRIAL, 'trial_ends_at' => now()->subDays(5)]);

    $payment = app(SubscriptionService::class)->extend($this->tenant, 30, $this->superAdmin, 149000, 1, 'Transfer bank');

    $tenant = $this->tenant->fresh();

    expect($tenant->status)->toBe(Tenant::STATUS_ACTIVE)
        ->and($tenant->subscription_ends_at->equalTo(now()->addDays(30)))->toBeTrue()
        ->and($tenant->isActive())->toBeTrue()
        ->and($payment->status)->toBe(SubscriptionPayment::STATUS_PAID)
        ->and($payment->amount)->toBe(149000.0);
});

it('stacks the new period on top of remaining days so nothing is lost', function () {
    $this->freezeSecond();
    $this->tenant->update(['status' => Tenant::STATUS_TRIAL, 'trial_ends_at' => now()->addDays(10)]);

    app(SubscriptionService::class)->extend($this->tenant, 30, $this->superAdmin, 149000);

    expect($this->tenant->fresh()->subscription_ends_at->equalTo(now()->addDays(40)))->toBeTrue();

    app(SubscriptionService::class)->extend($this->tenant->fresh(), 90, $this->superAdmin, 399000);

    expect($this->tenant->fresh()->subscription_ends_at->equalTo(now()->addDays(130)))->toBeTrue();
});

it('locks a paid tenant once the subscription end date passes, but keeps legacy unlimited tenants active', function () {
    $this->tenant->update(['status' => Tenant::STATUS_ACTIVE, 'subscription_ends_at' => now()->subMinute()]);
    expect($this->tenant->fresh()->isActive())->toBeFalse();

    $this->tenant->update(['subscription_ends_at' => null]);
    expect($this->tenant->fresh()->isActive())->toBeTrue()
        ->and($this->tenant->fresh()->accessEndsAt())->toBeNull();
});

it('keeps one pending renewal request per cafe and confirms it once', function () {
    $service = app(SubscriptionService::class);

    $first = $service->requestRenewal($this->tenant, $this->owner, 1);
    $second = $service->requestRenewal($this->tenant, $this->owner, 3);

    expect($second->getKey())->toBe($first->getKey())
        ->and($second->amount)->toBe(399000.0)
        ->and($second->days)->toBe(90)
        ->and(SubscriptionPayment::query()->pending()->count())->toBe(1);

    $confirmed = $service->confirm($second, $this->superAdmin, 399000, 'QRIS');

    expect($confirmed->status)->toBe(SubscriptionPayment::STATUS_PAID)
        ->and($confirmed->confirmed_by)->toBe($this->superAdmin->getKey())
        ->and($this->tenant->fresh()->status)->toBe(Tenant::STATUS_ACTIVE);

    expect(fn () => $service->confirm($confirmed, $this->superAdmin))->toThrow(ValidationException::class);
});

it('rejects unknown plans', function () {
    expect(fn () => app(SubscriptionService::class)->requestRenewal($this->tenant, $this->owner, 5))
        ->toThrow(ValidationException::class);
});

it('lets the owner request a renewal from the subscription page', function () {
    app(TenantManager::class)->set($this->tenant);

    Livewire::actingAs($this->owner)
        ->test(Subscription::class)
        ->assertSee('Perpanjang Langganan')
        ->assertSee('Hubungi Admin Sitrans')
        ->call('selectPlan', 6)
        ->call('requestRenewal')
        ->assertHasNoErrors()
        ->assertSee('Menunggu konfirmasi admin');

    $pending = SubscriptionPayment::query()->pending()->firstOrFail();

    expect($pending->months)->toBe(6)
        ->and($pending->amount)->toBe(749000.0)
        ->and($pending->requested_by)->toBe($this->owner->getKey());
});

it('builds a WhatsApp link to the admin with the request details', function () {
    config(['sitrans.admin_contact.whatsapp' => '+62 812-3456-7890']);
    app(TenantManager::class)->set($this->tenant);
    app(SubscriptionService::class)->requestRenewal($this->tenant, $this->owner, 3);

    $page = Livewire::actingAs($this->owner)->test(Subscription::class)->instance();

    expect($page->whatsappUrl())
        ->toStartWith('https://wa.me/6281234567890?text=')
        ->toContain(rawurlencode('Kopi Langganan'))
        ->toContain(rawurlencode('3 bulan'));
});

it('hides the WhatsApp button when no admin number is configured', function () {
    config(['sitrans.admin_contact.whatsapp' => null]);
    app(TenantManager::class)->set($this->tenant);

    expect(Livewire::actingAs($this->owner)->test(Subscription::class)->instance()->whatsappUrl())->toBeNull();
});

it('does not let other staff request renewals even when the page is open for them', function () {
    $this->tenant->update(['status' => Tenant::STATUS_TRIAL, 'trial_ends_at' => now()->subDay()]);
    app(TenantManager::class)->set($this->tenant->fresh());
    $manager = billingStaff(RoleDefinitions::MANAGER);

    Livewire::actingAs($manager)
        ->test(Subscription::class)
        ->assertDontSee('Perpanjang Langganan')
        ->assertSee('Hubungi Admin Sitrans')
        ->call('requestRenewal')
        ->assertForbidden();

    expect(SubscriptionPayment::query()->count())->toBe(0);
});

it('lets the super admin add time to a cafe from the tenants table', function () {
    $this->freezeSecond();
    Filament::setCurrentPanel('admin');
    $this->tenant->update(['status' => Tenant::STATUS_TRIAL, 'trial_ends_at' => now()->subDay()]);

    Livewire::actingAs($this->superAdmin, 'admin')
        ->test(ListTenants::class)
        ->callTableAction('add_time', $this->tenant, data: [
            'duration' => '3',
            'amount' => 399000,
            'method' => 'Transfer bank',
            'note' => 'Bayar via BCA',
        ])
        ->assertHasNoTableActionErrors();

    $tenant = $this->tenant->fresh();
    $payment = SubscriptionPayment::query()->firstOrFail();

    expect($tenant->status)->toBe(Tenant::STATUS_ACTIVE)
        ->and($tenant->subscription_ends_at->equalTo(now()->addDays(90)))->toBeTrue()
        ->and($payment->amount)->toBe(399000.0)
        ->and($payment->months)->toBe(3)
        ->and($payment->confirmed_by)->toBe($this->superAdmin->getKey());
});

it('lets the super admin add a custom number of bonus days', function () {
    $this->freezeSecond();
    Filament::setCurrentPanel('admin');
    $this->tenant->update(['status' => Tenant::STATUS_TRIAL, 'trial_ends_at' => now()->subDay()]);

    Livewire::actingAs($this->superAdmin, 'admin')
        ->test(ListTenants::class)
        ->callTableAction('add_time', $this->tenant, data: [
            'duration' => 'custom',
            'custom_days' => 7,
            'amount' => 0,
            'method' => 'Bonus',
        ])
        ->assertHasNoTableActionErrors();

    expect($this->tenant->fresh()->subscription_ends_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and(SubscriptionPayment::query()->firstOrFail()->amount)->toBe(0.0);
});

it('confirms a pending renewal from the admin revenue list', function () {
    Filament::setCurrentPanel('admin');
    $pending = app(SubscriptionService::class)->requestRenewal($this->tenant, $this->owner, 1);

    Livewire::actingAs($this->superAdmin, 'admin')
        ->test(ListSubscriptionPayments::class)
        ->assertCanSeeTableRecords([$pending])
        ->callTableAction('confirm', $pending, data: ['amount' => 149000, 'method' => 'QRIS'])
        ->assertHasNoTableActionErrors();

    expect($pending->fresh()->status)->toBe(SubscriptionPayment::STATUS_PAID)
        ->and($pending->fresh()->method)->toBe('QRIS');
});

it('shows platform revenue on the super admin dashboard', function () {
    SubscriptionPayment::factory()->create(['tenant_id' => $this->tenant->getKey(), 'amount' => 399000, 'paid_at' => now()]);

    Filament::setCurrentPanel('admin');

    $this->actingAs($this->superAdmin, 'admin')->get('/admin')->assertSuccessful();

    Livewire::actingAs($this->superAdmin, 'admin')
        ->test(PlatformOverview::class)
        ->assertSee('Pendapatan Bulan Ini')
        ->assertSee('Total Pendapatan')
        ->assertSee('Rp 399.000');
});

it('blocks tenant owners from the admin revenue pages', function () {
    $this->actingAs($this->owner, 'admin')->get('/admin/subscription-payments')->assertForbidden();
});

it('notifies super admins when an owner requests a renewal', function () {
    app(SubscriptionService::class)->requestRenewal($this->tenant, $this->owner, 3);

    $notification = $this->superAdmin->fresh()->notifications()->first();

    expect($notification)->not->toBeNull()
        ->and($notification->data['title'])->toBe('Pengajuan perpanjangan baru')
        ->and($notification->data['body'])->toContain('Kopi Langganan')
        ->and($notification->data['body'])->toContain('3 bulan');
});

it('notifies the owner when the renewal is confirmed', function () {
    $pending = app(SubscriptionService::class)->requestRenewal($this->tenant, $this->owner, 1);
    app(SubscriptionService::class)->confirm($pending, $this->superAdmin, 149000, 'QRIS');

    expect($this->owner->fresh()->notifications()->first()?->data['title'])->toBe('Perpanjangan langganan disetujui');
});

it('rejects a renewal with a reason the owner can read', function () {
    Filament::setCurrentPanel('admin');
    $pending = app(SubscriptionService::class)->requestRenewal($this->tenant, $this->owner, 1);
    $endsBefore = $this->tenant->fresh()->accessEndsAt();

    Livewire::actingAs($this->superAdmin, 'admin')
        ->test(ListSubscriptionPayments::class)
        ->assertSet('activeTab', 'pending')
        ->assertCanSeeTableRecords([$pending])
        ->callTableAction('cancel', $pending, data: ['reason' => 'Bukti transfer belum diterima'])
        ->assertHasNoTableActionErrors();

    $pending->refresh();

    expect($pending->status)->toBe(SubscriptionPayment::STATUS_CANCELLED)
        ->and($pending->note)->toBe('Ditolak admin: Bukti transfer belum diterima')
        ->and($pending->confirmed_by)->toBe($this->superAdmin->getKey())
        ->and($this->tenant->fresh()->accessEndsAt()?->equalTo($endsBefore))->toBeTrue()
        ->and($this->owner->fresh()->notifications()->first()?->data['body'])->toContain('Bukti transfer belum diterima');
});

it('requires a reason to reject a renewal', function () {
    Filament::setCurrentPanel('admin');
    $pending = app(SubscriptionService::class)->requestRenewal($this->tenant, $this->owner, 1);

    Livewire::actingAs($this->superAdmin, 'admin')
        ->test(ListSubscriptionPayments::class)
        ->callTableAction('cancel', $pending, data: ['reason' => ''])
        ->assertHasTableActionErrors(['reason' => 'required']);

    expect($pending->fresh()->isPending())->toBeTrue();
});

it('flags cafes with a pending renewal in the tenants table', function () {
    Filament::setCurrentPanel('admin');
    app(SubscriptionService::class)->requestRenewal($this->tenant, $this->owner, 1);

    Livewire::actingAs($this->superAdmin, 'admin')
        ->test(ListTenants::class)
        ->assertSee('Menunggu konfirmasi')
        ->assertTableActionVisible('review_request', $this->tenant)
        ->filterTable('has_pending_request')
        ->assertCanSeeTableRecords([$this->tenant]);
});
