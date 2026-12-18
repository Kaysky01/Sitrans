<?php

use App\Livewire\Auth\Register;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

it('sends basic security headers', function () {
    $this->get('/')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
});

it('does not allow is_super_admin to be mass assigned', function () {
    $user = new User;
    $user->fill(['name' => 'X', 'email' => 'x@example.test', 'password' => 'secret123', 'is_super_admin' => true]);

    expect($user->is_super_admin)->toBeNull();
});

it('throttles registration submissions per IP', function () {
    RateLimiter::clear('register-submit:127.0.0.1');

    $component = Livewire::test(Register::class);

    for ($i = 0; $i < 10; $i++) {
        $component->set('email', 'bukan-email')->call('register');
    }

    $component->set('cafe_name', 'Kopi Spam')
        ->set('name', 'Spammer')
        ->set('email', 'spam@example.test')
        ->set('password', 'password123')
        ->set('password_confirmation', 'password123')
        ->set('agree', true)
        ->call('register')
        ->assertHasErrors('email');

    expect(User::query()->where('email', 'spam@example.test')->exists())->toBeFalse();
});

it('reads the real visitor IP only when the request comes through Cloudflare', function () {
    Route::get('/_test-ip', fn () => request()->ip());

    // Dari IP Cloudflare: X-Forwarded-For dipercaya.
    $this->withServerVariables(['REMOTE_ADDR' => '172.64.10.20'])
        ->withHeader('X-Forwarded-For', '36.80.1.2')
        ->get('/_test-ip')
        ->assertSee('36.80.1.2');

    // Langsung ke server dengan header palsu: diabaikan.
    $this->withServerVariables(['REMOTE_ADDR' => '45.10.20.30'])
        ->withHeader('X-Forwarded-For', '36.80.1.2')
        ->get('/_test-ip')
        ->assertSee('45.10.20.30');
});

it('keeps the admin login separate from the cafe side', function () {
    $admin = User::factory()->superAdmin()->create();

    $this->actingAs($admin, 'admin')->get('/admin')->assertSuccessful();
    auth()->shouldUse('web');

    // Di sisi kafe, super admin dianggap belum login.
    $this->assertGuest('web');
    $this->get('/')->assertOk()->assertDontSee('Buka Kasir');
    $this->get('/app/login')->assertOk();
    $this->get('/register')->assertOk();
    $this->get('/pos')->assertRedirect('/app/login');
});

it('sends guests to the cafe login instead of crashing', function () {
    $this->get('/pos')->assertRedirect('/app/login');
    $this->get('/admin')->assertRedirect('/admin/login');
});
