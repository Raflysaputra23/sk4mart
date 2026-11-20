<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StoreSettingController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\UserController;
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
        'Cache-Control' => 'no-cache, must-revalidate',
    ]);
});

Route::get('/sw.js', function () {
    $path = public_path('sw.js');
    abort_unless(is_file($path), 404);

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'application/javascript; charset=UTF-8',
        'Service-Worker-Allowed' => '/',
        'Cache-Control' => 'no-cache, must-revalidate',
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
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        Route::get('/products', [ProductController::class, 'index'])->name('products.index');

        Route::get('/shifts', [ShiftController::class, 'index'])->name('shifts.index');
        Route::get('/shifts/{cashShift}', [ShiftController::class, 'show'])->whereNumber('cashShift')->name('shifts.show');
        Route::post('/shifts/open', [ShiftController::class, 'open'])->name('shifts.open');
        Route::post('/shifts/{cashShift}/close', [ShiftController::class, 'close'])->whereNumber('cashShift')->name('shifts.close');

        Route::get('/pos', [PosController::class, 'index'])->name('pos.index');
        Route::get('/pos/products', [PosController::class, 'products'])->name('pos.products');
        Route::get('/pos/pending', [PosController::class, 'pending'])->name('pos.pending');
        Route::post('/pos/checkout', [PosController::class, 'checkout'])->name('pos.checkout');
        Route::post('/pos/sales/{sale}/confirm-payment', [PosController::class, 'confirmPayment'])->whereNumber('sale')->name('pos.sales.confirm-payment');
        Route::post('/pos/sales/{sale}/cancel-pending', [PosController::class, 'cancelPending'])->whereNumber('sale')->name('pos.sales.cancel-pending');

        Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
        Route::get('/transactions/{sale}', [TransactionController::class, 'show'])->whereNumber('sale')->name('transactions.show');
        Route::get('/transactions/{sale}/receipt-data', [ReceiptController::class, 'data'])->whereNumber('sale')->name('transactions.receipt-data');
        Route::get('/transactions/{sale}/print', [ReceiptController::class, 'print'])->whereNumber('sale')->name('transactions.print');
        Route::post('/transactions/{sale}/confirm-payment', [TransactionController::class, 'confirmPayment'])->whereNumber('sale')->name('transactions.confirm-payment');
        Route::post('/transactions/{sale}/cancel-pending', [TransactionController::class, 'cancelPending'])->whereNumber('sale')->name('transactions.cancel-pending');
    });

    Route::middleware('role:admin')->group(function () {
        Route::post('/transactions/{sale}/cancel-completed', [TransactionController::class, 'cancelCompleted'])->whereNumber('sale')->name('transactions.cancel-completed');
        Route::get('/products/create', [ProductController::class, 'create'])->name('products.create');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::get('/products/{product}/edit', [ProductController::class, 'edit'])->whereNumber('product')->name('products.edit');
        Route::put('/products/{product}', [ProductController::class, 'update'])->whereNumber('product')->name('products.update');
        Route::delete('/products/{product}', [ProductController::class, 'destroy'])->whereNumber('product')->name('products.destroy');

        Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::put('/categories/{category}', [CategoryController::class, 'update'])->whereNumber('category')->name('categories.update');
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->whereNumber('category')->name('categories.destroy');

        Route::get('/stock', [StockController::class, 'index'])->name('stock.index');
        Route::post('/stock/in', [StockController::class, 'storeIn'])->name('stock.in');
        Route::post('/stock/out', [StockController::class, 'storeOut'])->name('stock.out');
        Route::post('/stock/adjustment', [StockController::class, 'storeAdjustment'])->name('stock.adjustment');

        Route::get('/settings', [StoreSettingController::class, 'index'])->name('settings.index');
        Route::put('/settings', [StoreSettingController::class, 'update'])->name('settings.update');

        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/pdf', [ReportController::class, 'exportPdf'])->name('reports.pdf');
        Route::get('/reports/excel', [ReportController::class, 'exportExcel'])->name('reports.excel');

        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->whereNumber('user')->name('users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->whereNumber('user')->name('users.update');
        Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword'])->whereNumber('user')->name('users.reset-password');

        Route::get('/activity-logs', [ActivityLogController::class, 'index'])->name('activity-logs.index');
    });
});
