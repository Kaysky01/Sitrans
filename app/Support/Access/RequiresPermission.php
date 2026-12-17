<?php

namespace App\Support\Access;

/**
 * Untuk komponen Livewire di luar resource Filament (kasir, struk, antrean).
 *
 * Middleware route hanya berjalan saat halaman pertama kali dibuka. Hook
 * `boot` ini berjalan di SETIAP request Livewire, jadi staf yang perannya
 * diturunkan atau dinonaktifkan langsung kehilangan akses walaupun
 * halamannya masih terbuka.
 */
trait RequiresPermission
{
    abstract protected function requiredPermission(): string;

    public function bootRequiresPermission(): void
    {
        abort_unless(auth()->user()?->can($this->requiredPermission()) ?? false, 403);
    }
}
