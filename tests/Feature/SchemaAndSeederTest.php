<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\CashShift;
use App\Models\Category;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\StoreSetting;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SchemaAndSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_postgresql_schema_constraints_and_default_seeders_work(): void
    {
        $this->seed();
        $this->assertDatabaseHas('users', ['username' => 'admin', 'role' => 'admin', 'is_active' => true]);
        $this->assertDatabaseHas('users', ['username' => 'kasir', 'role' => 'kasir', 'is_active' => true]);
        $this->assertDatabaseHas('store_settings', ['store_name' => 'SK4MART', 'receipt_paper_size' => '58mm']);

        $this->expectException(QueryException::class);
        Product::create([
            'category_id' => Category::first()->id,
            'code' => 'NEG-01',
            'name' => 'Test Negative',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => -1,
            'min_stock' => 1,
            'unit' => 'pcs',
        ]);
    }

    public function test_cash_shifts_partial_unique_index_allows_only_one_open_shift_per_user(): void
    {
        $this->seed();
        $kasir = User::where('username', 'kasir')->firstOrFail();

        CashShift::create([
            'user_id' => $kasir->id,
            'opening_cash' => 50000,
            'closing_cash' => 150000,
            'expected_cash' => 150000,
            'difference' => 0,
            'opened_at' => now()->subHours(8),
            'closed_at' => now()->subHours(1),
            'status' => 'closed',
        ]);

        CashShift::create([
            'user_id' => $kasir->id,
            'opening_cash' => 100000,
            'opened_at' => now(),
            'status' => 'open',
        ]);

        $this->assertSame(2, CashShift::where('user_id', $kasir->id)->count());

        $this->expectException(QueryException::class);
        CashShift::create([
            'user_id' => $kasir->id,
            'opening_cash' => 200000,
            'opened_at' => now(),
            'status' => 'open',
        ]);
    }

    public function test_store_setting_current_bootstraps_default_singleton_when_empty(): void
    {
        $this->assertDatabaseCount('store_settings', 0);

        $setting = StoreSetting::current();

        $this->assertInstanceOf(StoreSetting::class, $setting);
        $this->assertSame('SK4MART', $setting->store_name);
        $this->assertSame('SK4MART - BUSINESS CENTER', $setting->receipt_title);
        $this->assertSame('Terima kasih telah berbelanja di SK4MART.', $setting->receipt_footer);
        $this->assertTrue($setting->show_logo_on_receipt);
        $this->assertTrue($setting->auto_print_receipt);
        $this->assertSame('58mm', $setting->receipt_paper_size);

        $secondCall = StoreSetting::current();
        $this->assertSame($setting->id, $secondCall->id);
        $this->assertDatabaseCount('store_settings', 1);
    }

    public function test_models_relations_helpers_and_activity_logger_work(): void
    {
        $this->seed();

        $admin = User::where('username', 'admin')->firstOrFail();
        $kasir = User::where('username', 'kasir')->firstOrFail();

        $this->assertTrue($admin->isAdmin());
        $this->assertFalse($admin->isKasir());
        $this->assertTrue($kasir->isKasir());
        $this->assertFalse($kasir->isAdmin());
        $this->assertTrue(Hash::check('password', $admin->password));
        $this->assertTrue(Hash::check('password', $kasir->password));

        $category = Category::firstOrFail();
        $lowProduct = Product::create([
            'category_id' => $category->id,
            'code' => 'LOW-01',
            'name' => 'Produk Stok Tipis',
            'image' => 'products/sample.png',
            'purchase_price' => 3000,
            'selling_price' => 5000,
            'stock' => 2,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $this->assertTrue($lowProduct->isLowStock());
        $this->assertNotNull($lowProduct->imageUrl());
        $this->assertStringContainsString('products/sample.png', $lowProduct->imageUrl());

        $noImageProduct = Product::create([
            'category_id' => $category->id,
            'code' => 'SAFE-01',
            'name' => 'Produk Stok Aman',
            'purchase_price' => 4000,
            'selling_price' => 6000,
            'stock' => 20,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $this->assertFalse($noImageProduct->isLowStock());
        $this->assertNull($noImageProduct->imageUrl());

        $shift = CashShift::create([
            'user_id' => $kasir->id,
            'opening_cash' => 100000,
            'opened_at' => now(),
            'status' => 'open',
        ]);

        $sale = Sale::create([
            'invoice_number' => 'INV-20261119-0001',
            'user_id' => $kasir->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => now(),
            'total_amount' => 10000,
            'status' => 'cancelled',
            'cancelled_by' => $admin->id,
            'cancelled_at' => now(),
            'cancellation_reason' => 'Uji relasi pembatalan',
        ]);

        $saleItem = SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $lowProduct->id,
            'product_name' => $lowProduct->name,
            'price' => $lowProduct->selling_price,
            'quantity' => 2,
            'subtotal' => 10000,
        ]);

        $payment = Payment::create([
            'sale_id' => $sale->id,
            'method' => 'cash',
            'amount_paid' => 10000,
            'change_amount' => 0,
            'payment_status' => 'refunded',
            'paid_at' => now(),
        ]);

        $movement = StockMovement::create([
            'product_id' => $lowProduct->id,
            'user_id' => $admin->id,
            'type' => 'in',
            'quantity' => 5,
            'stock_before' => 0,
            'stock_after' => 5,
            'reason' => 'Stok awal',
            'description' => 'Uji relasi stok',
        ]);

        $log = ActivityLogger::log($admin, 'test_activity', 'Uji pencatatan aktivitas', '127.0.0.1');

        $this->assertSame($kasir->id, $sale->user->id);
        $this->assertSame($shift->id, $sale->cashShift->id);
        $this->assertSame($admin->id, $sale->cancelledByUser->id);
        $this->assertCount(1, $sale->items);
        $this->assertSame($saleItem->id, $sale->items->first()->id);
        $this->assertSame($payment->id, $sale->payment->id);
        $this->assertSame($lowProduct->id, $saleItem->product->id);
        $this->assertSame($lowProduct->id, $movement->product->id);
        $this->assertInstanceOf(ActivityLog::class, $log);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'test_activity',
            'description' => 'Uji pencatatan aktivitas',
            'ip_address' => '127.0.0.1',
        ]);
    }

    public function test_default_seeder_seeds_starter_categories_and_products_idempotently(): void
    {
        $this->seed();
        $this->seed();

        $this->assertDatabaseHas('categories', ['name' => 'Makanan']);
        $this->assertDatabaseHas('categories', ['name' => 'Minuman']);
        $this->assertDatabaseHas('categories', ['name' => 'Alat Tulis']);
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('categories', 3);
        $this->assertDatabaseCount('store_settings', 1);
        $this->assertGreaterThanOrEqual(6, Product::count());
    }
}
