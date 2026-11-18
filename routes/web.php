<?php

use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
})->name('home');

Route::get('/manifest.webmanifest', function () {
    $path = public_path('manifest.webmanifest');
    abort_unless(is_file($path), 404);

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'application/manifest+json; charset=UTF-8',
    ]);
});

Route::get('/sw.js', function () {
    $path = public_path('sw.js');
    abort_unless(is_file($path), 404);

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'application/javascript; charset=UTF-8',
        'Service-Worker-Allowed' => '/',
    ]);
});

Route::get('/offline.html', function () {
    $path = public_path('offline.html');
    abort_unless(is_file($path), 404);

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/html; charset=UTF-8',
    ]);
});

Route::get('/icons/{icon}', function (string $icon) {
    $path = public_path('icons/'.$icon);
    abort_unless(is_file($path), 404);

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'image/png',
    ]);
})->where('icon', 'icon-(192|512)\.png');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::middleware('role:admin,kasir')->group(function () {
        // TODO: Replace /dashboard closure with DashboardController in Task 8.
        Route::view('/dashboard', 'dashboard.index')->name('dashboard');

        // TODO: Replace placeholder routes below in Tasks 3, 5, and 6.
        Route::view('/pos', 'placeholders.coming-soon', ['title' => 'Kasir (POS)'])->name('pos.index');
        Route::view('/products', 'placeholders.coming-soon', ['title' => 'Daftar Produk'])->name('products.index');
        Route::view('/transactions', 'placeholders.coming-soon', ['title' => 'Riwayat Transaksi'])->name('transactions.index');
        Route::view('/shifts', 'placeholders.coming-soon', ['title' => 'Shift Kasir'])->name('shifts.index');
    });

    Route::middleware('role:admin')->group(function () {
        // TODO: Replace placeholder admin routes below in Tasks 3, 4, 7, and 8.
        Route::view('/products/create', 'placeholders.coming-soon', ['title' => 'Tambah Produk'])->name('products.create');
        Route::view('/categories', 'placeholders.coming-soon', ['title' => 'Kategori Produk'])->name('categories.index');
        Route::view('/stock', 'placeholders.coming-soon', ['title' => 'Manajemen Stok'])->name('stock.index');
        Route::view('/reports', 'placeholders.coming-soon', ['title' => 'Laporan'])->name('reports.index');
        Route::view('/users', 'placeholders.coming-soon', ['title' => 'Pengguna'])->name('users.index');
        Route::view('/activity-logs', 'placeholders.coming-soon', ['title' => 'Log Aktivitas'])->name('activity-logs.index');
        Route::view('/settings', 'placeholders.coming-soon', ['title' => 'Pengaturan Toko'])->name('settings.index');
    });
});
