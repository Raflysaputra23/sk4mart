<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StockManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_record_stock_in_and_movement_history_stores_before_and_after(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::create(['name' => 'Minuman']);
        $product = Product::create([
            'category_id' => $category->id,
            'code' => 'MNM-501',
            'name' => 'Susu UHT Cokelat',
            'purchase_price' => 4000,
            'selling_price' => 5500,
            'stock' => 10,
            'min_stock' => 5,
            'unit' => 'kotak',
            'is_active' => true,
        ]);

        $page = $this->actingAs($admin)->get('/stock');
        $page->assertOk()
            ->assertSee('Manajemen Stok')
            ->assertSee('Barang Masuk')
            ->assertSee('Barang Keluar')
            ->assertSee('Penyesuaian Stok')
            ->assertSee('Riwayat Pergerakan Stok');
        $this->assertStringNotContainsString("\u{2014}", $page->getContent());

        // Validation rejects quantity < 1 and quantity > int32 max
        $this->actingAs($admin)
            ->from('/stock')
            ->post('/stock/in', [
                '_stock_tab' => 'in',
                'product_id' => $product->id,
                'quantity' => 0,
                'description' => 'Restok pagi',
            ])
            ->assertRedirect('/stock')
            ->assertSessionHasErrors('quantity');

        $this->actingAs($admin)
            ->from('/stock')
            ->post('/stock/in', [
                '_stock_tab' => 'in',
                'product_id' => $product->id,
                'quantity' => 2147483648,
                'description' => 'Terlalu besar',
            ])
            ->assertRedirect('/stock')
            ->assertSessionHasErrors('quantity');

        $this->assertSame(10, $product->fresh()->stock);
        $this->assertSame(0, StockMovement::count());

        // Valid stock in (TC-10)
        $response = $this->actingAs($admin)
            ->from('/stock')
            ->post('/stock/in', [
                '_stock_tab' => 'in',
                'product_id' => $product->id,
                'quantity' => 15,
                'description' => 'Kiriman distributor utama',
            ]);

        $response->assertRedirect('/stock')
            ->assertSessionHas('success');

        $this->assertSame(25, $product->fresh()->stock);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'user_id' => $admin->id,
            'type' => 'in',
            'quantity' => 15,
            'stock_before' => 10,
            'stock_after' => 25,
            'description' => 'Kiriman distributor utama',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'stock_in',
        ]);

        // Sequential service call records updated stock_before and stock_after
        $secondMovement = app(StockService::class)->recordIn($product, 5, null, $admin);
        $this->assertSame(25, $secondMovement->stock_before);
        $this->assertSame(30, $secondMovement->stock_after);
        $this->assertSame(30, $product->fresh()->stock);

        $historyPage = $this->actingAs($admin)->get('/stock?tab=history');
        $historyPage->assertOk()
            ->assertSee('Susu UHT Cokelat')
            ->assertSee('Kiriman distributor utama')
            ->assertSee('10')
            ->assertSee('25')
            ->assertSee('30');
        $this->assertStringNotContainsString("\u{2014}", $historyPage->getContent());
    }

    public function test_admin_stock_out_requires_reason_and_rejects_amount_exceeding_stock(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::create(['name' => 'Makanan']);
        $product = Product::create([
            'category_id' => $category->id,
            'code' => 'MKN-502',
            'name' => 'Roti Keju Lumer',
            'purchase_price' => 3500,
            'selling_price' => 5000,
            'stock' => 8,
            'min_stock' => 3,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $page = $this->actingAs($admin)->get('/stock');
        $page->assertOk()
            ->assertSee('rusak')
            ->assertSee('hilang')
            ->assertSee('kedaluwarsa')
            ->assertSee('kebutuhan internal')
            ->assertSee('lainnya');

        // Blank/whitespace reason is rejected (BR-07)
        $this->actingAs($admin)
            ->from('/stock')
            ->post('/stock/out', [
                '_stock_tab' => 'out',
                'product_id' => $product->id,
                'quantity' => 2,
                'reason' => '   ',
                'description' => 'Tanpa alasan jelas',
            ])
            ->assertRedirect('/stock')
            ->assertSessionHasErrors('reason');

        $this->assertSame(8, $product->fresh()->stock);
        $this->assertSame(0, StockMovement::count());

        // Quantity exceeding available stock is rejected (TC-11, BR-04)
        $exceedResponse = $this->actingAs($admin)
            ->from('/stock')
            ->followingRedirects()
            ->post('/stock/out', [
                '_stock_tab' => 'out',
                'product_id' => $product->id,
                'quantity' => 9,
                'reason' => 'rusak',
                'description' => 'Melebihi stok tersedia',
            ]);

        $exceedResponse->assertOk()
            ->assertSee('melebihi stok tersedia')
            ->assertSee("activeTab: 'out'", false);

        $this->assertSame(8, $product->fresh()->stock);
        $this->assertSame(0, StockMovement::count());

        // Quantity < 1 and > int32 max are rejected
        $this->actingAs($admin)
            ->from('/stock')
            ->post('/stock/out', [
                '_stock_tab' => 'out',
                'product_id' => $product->id,
                'quantity' => 0,
                'reason' => 'rusak',
            ])
            ->assertRedirect('/stock')
            ->assertSessionHasErrors('quantity');

        $this->actingAs($admin)
            ->from('/stock')
            ->post('/stock/out', [
                '_stock_tab' => 'out',
                'product_id' => $product->id,
                'quantity' => 2147483648,
                'reason' => 'rusak',
            ])
            ->assertRedirect('/stock')
            ->assertSessionHasErrors('quantity');

        // Valid stock out reduces stock and records reason (TC-11)
        $this->actingAs($admin)
            ->from('/stock')
            ->post('/stock/out', [
                '_stock_tab' => 'out',
                'product_id' => $product->id,
                'quantity' => 3,
                'reason' => 'kedaluwarsa',
                'description' => 'Tarik dari etalase sore',
            ])
            ->assertRedirect('/stock')
            ->assertSessionHas('success');

        $this->assertSame(5, $product->fresh()->stock);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'user_id' => $admin->id,
            'type' => 'out',
            'quantity' => 3,
            'stock_before' => 8,
            'stock_after' => 5,
            'reason' => 'kedaluwarsa',
            'description' => 'Tarik dari etalase sore',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'stock_out',
        ]);
    }

    public function test_admin_can_adjust_stock_to_actual_count_with_mandatory_reason(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::create(['name' => 'Alat Tulis']);
        $product = Product::create([
            'category_id' => $category->id,
            'code' => 'ATK-503',
            'name' => 'Buku Tulis 58 Lembar',
            'purchase_price' => 3500,
            'selling_price' => 5500,
            'stock' => 12,
            'min_stock' => 4,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        // Missing reason and negative/overflow actual_stock are rejected (BR-04, BR-07)
        $this->actingAs($admin)
            ->from('/stock')
            ->post('/stock/adjustment', [
                '_stock_tab' => 'adjustment',
                'product_id' => $product->id,
                'actual_stock' => -1,
                'reason' => '   ',
            ])
            ->assertRedirect('/stock')
            ->assertSessionHasErrors(['actual_stock', 'reason']);

        $this->actingAs($admin)
            ->from('/stock')
            ->post('/stock/adjustment', [
                '_stock_tab' => 'adjustment',
                'product_id' => $product->id,
                'actual_stock' => 2147483648,
                'reason' => 'Opname',
            ])
            ->assertRedirect('/stock')
            ->assertSessionHasErrors('actual_stock');

        $this->assertSame(12, $product->fresh()->stock);

        // Adjust upward: 12 -> 17
        $this->actingAs($admin)
            ->from('/stock')
            ->post('/stock/adjustment', [
                '_stock_tab' => 'adjustment',
                'product_id' => $product->id,
                'actual_stock' => 17,
                'reason' => 'Stok opname mingguan',
                'description' => 'Ditemukan 5 pcs di gudang cadangan',
            ])
            ->assertRedirect('/stock')
            ->assertSessionHas('success');

        $this->assertSame(17, $product->fresh()->stock);
        $upMovement = StockMovement::query()->where('product_id', $product->id)->latest('id')->firstOrFail();
        $this->assertSame('adjustment', $upMovement->type);
        $this->assertSame(5, $upMovement->quantity);
        $this->assertSame(12, $upMovement->stock_before);
        $this->assertSame(17, $upMovement->stock_after);
        $this->assertSame('Stok opname mingguan', $upMovement->reason);
        $this->assertStringContainsString('Ditemukan 5 pcs di gudang cadangan', (string) $upMovement->description);

        // Adjust downward: 17 -> 0
        $this->actingAs($admin)
            ->from('/stock')
            ->post('/stock/adjustment', [
                '_stock_tab' => 'adjustment',
                'product_id' => $product->id,
                'actual_stock' => 0,
                'reason' => 'Koreksi fisik rak kosong',
                'description' => null,
            ])
            ->assertRedirect('/stock')
            ->assertSessionHas('success');

        $this->assertSame(0, $product->fresh()->stock);
        $downMovement = StockMovement::query()->where('product_id', $product->id)->latest('id')->firstOrFail();
        $this->assertSame('adjustment', $downMovement->type);
        $this->assertSame(17, $downMovement->quantity);
        $this->assertSame(17, $downMovement->stock_before);
        $this->assertSame(0, $downMovement->stock_after);
        $this->assertSame('Koreksi fisik rak kosong', $downMovement->reason);
        $this->assertNotEmpty($downMovement->description);
        // Zero-difference adjustment records cleanly without negative quantity
        $sameCountMovement = app(StockService::class)->recordAdjustment(
            $product->fresh(),
            0,
            'Verifikasi stok nol',
            null,
            $admin
        );
        $this->assertSame(0, $sameCountMovement->quantity);
        $this->assertSame(0, $sameCountMovement->stock_before);
        $this->assertSame(0, $sameCountMovement->stock_after);
        $this->assertStringContainsString('Stok sesuai catatan sistem', (string) $sameCountMovement->description);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'stock_adjustment',
        ]);
    }

    public function test_low_stock_alert_flags_active_products_at_or_below_min_stock(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::create(['name' => 'Umum']);

        Product::create([
            'category_id' => $category->id,
            'code' => 'LOW-000',
            'name' => 'Produk Habis Total',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => 0,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        Product::create([
            'category_id' => $category->id,
            'code' => 'LOW-001',
            'name' => 'Produk Batas Minimum',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => 5,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        Product::create([
            'category_id' => $category->id,
            'code' => 'LOW-002',
            'name' => 'Produk Di Bawah Minimum',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => 2,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        Product::create([
            'category_id' => $category->id,
            'code' => 'SAFE-001',
            'name' => 'Produk Stok Aman Sekali',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => 6,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        Product::create([
            'category_id' => $category->id,
            'code' => 'OFF-001',
            'name' => 'Produk Nonaktif Stok Rendah',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => 1,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => false,
        ]);

        $response = $this->actingAs($admin)->get('/stock');
        $response->assertOk();

        $html = $response->getContent();
        $this->assertMatchesRegularExpression('/<section aria-label="Peringatan stok menipis"[^>]*>.*?<\/section>/s', $html);
        preg_match('/<section aria-label="Peringatan stok menipis"[^>]*>.*?<\/section>/s', $html, $match);
        $alertBanner = $match[0] ?? '';

        $this->assertStringContainsString('Produk Habis Total', $alertBanner);
        $this->assertStringContainsString('Produk Batas Minimum', $alertBanner);
        $this->assertStringContainsString('Produk Di Bawah Minimum', $alertBanner);
        $this->assertStringContainsString('Stok Habis', $alertBanner);
        $this->assertStringNotContainsString('Produk Stok Aman Sekali', $alertBanner);
        $this->assertStringNotContainsString('Produk Nonaktif Stok Rendah', $alertBanner);
    }

    public function test_kasir_and_guest_cannot_access_or_mutate_stock_endpoints(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir']);
        $category = Category::create(['name' => 'Minuman']);
        $product = Product::create([
            'category_id' => $category->id,
            'code' => 'MNM-900',
            'name' => 'Kopi Kaleng',
            'purchase_price' => 4000,
            'selling_price' => 6000,
            'stock' => 10,
            'min_stock' => 3,
            'unit' => 'kaleng',
            'is_active' => true,
        ]);

        $this->get('/stock')->assertRedirect('/login');
        $this->post('/stock/in', ['product_id' => $product->id, 'quantity' => 5])->assertRedirect('/login');
        $this->post('/stock/out', ['product_id' => $product->id, 'quantity' => 2, 'reason' => 'rusak'])->assertRedirect('/login');
        $this->post('/stock/adjustment', ['product_id' => $product->id, 'actual_stock' => 5, 'reason' => 'opname'])->assertRedirect('/login');

        $this->actingAs($kasir)->get('/stock')->assertForbidden();
        $this->actingAs($kasir)->post('/stock/in', ['product_id' => $product->id, 'quantity' => 5])->assertForbidden();
        $this->actingAs($kasir)->post('/stock/out', ['product_id' => $product->id, 'quantity' => 2, 'reason' => 'rusak'])->assertForbidden();
        $this->actingAs($kasir)->post('/stock/adjustment', ['product_id' => $product->id, 'actual_stock' => 5, 'reason' => 'opname'])->assertForbidden();

        $this->assertSame(10, $product->fresh()->stock);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_stock_movement_history_filters_malformed_query_guards_and_bounded_queries(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::create(['name' => 'Snack']);
        $productA = Product::create([
            'category_id' => $category->id,
            'code' => 'SNK-001',
            'name' => 'Wafer Cokelat',
            'purchase_price' => 1500,
            'selling_price' => 2500,
            'stock' => 30,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        $productB = Product::create([
            'category_id' => $category->id,
            'code' => 'SNK-002',
            'name' => 'Biskuit Susu',
            'purchase_price' => 2000,
            'selling_price' => 3000,
            'stock' => 20,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        StockMovement::create([
            'product_id' => $productA->id,
            'user_id' => $admin->id,
            'type' => 'in',
            'quantity' => 10,
            'stock_before' => 20,
            'stock_after' => 30,
            'description' => 'Masuk hari kemarin',
            'created_at' => '2026-11-10 09:00:00',
        ]);

        StockMovement::create([
            'product_id' => $productA->id,
            'user_id' => $admin->id,
            'type' => 'out',
            'quantity' => 4,
            'stock_before' => 30,
            'stock_after' => 26,
            'reason' => 'rusak',
            'description' => 'Keluar target filter',
            'created_at' => '2026-11-15 14:30:00',
        ]);

        StockMovement::create([
            'product_id' => $productB->id,
            'user_id' => $admin->id,
            'type' => 'out',
            'quantity' => 2,
            'stock_before' => 20,
            'stock_after' => 18,
            'reason' => 'hilang',
            'description' => 'Keluar produk B',
            'created_at' => '2026-11-15 15:00:00',
        ]);

        // Filter by product, type, and date range
        $filtered = $this->actingAs($admin)->get('/stock?tab=history&product_id='.$productA->id.'&type=out&start_date=2026-11-14&end_date=2026-11-16');
        $filtered->assertOk()
            ->assertSee('Keluar target filter')
            ->assertDontSee('Masuk hari kemarin')
            ->assertDontSee('Keluar produk B');

        // Malformed array and invalid date query inputs are safely ignored without 500 errors
        $malformed = $this->actingAs($admin)->get('/stock?tab[]=bad&product_id[]=bad&type[]=bad&start_date=invalid-date&end_date=2026-02-31');
        $malformed->assertOk();
        $this->assertStringNotContainsString("\u{2014}", $malformed->getContent());

        // Add more movement rows and assert bounded query count (zero N+1 queries)
        for ($i = 0; $i < 12; $i++) {
            StockMovement::create([
                'product_id' => $i % 2 === 0 ? $productA->id : $productB->id,
                'user_id' => $admin->id,
                'type' => 'in',
                'quantity' => 1,
                'stock_before' => 10 + $i,
                'stock_after' => 11 + $i,
                'description' => "Batch uji {$i}",
            ]);
        }

        $this->actingAs($admin);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $historyResponse = $this->get('/stock?tab=history');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $historyResponse->assertOk();
        $html = $historyResponse->getContent();
        $this->assertStringContainsString('min-w-0', $html);
        $this->assertStringContainsString('flex-wrap', $html);
        $this->assertStringContainsString('min-h-[44px]', $html);

        $this->assertLessThanOrEqual(
            12,
            count($queries),
            'Expected bounded query count on /stock without N+1 queries, got '.count($queries)
        );
    }

    public function test_dashboard_stock_in_shortcut_preselects_active_product_without_filtering_history(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::create(['name' => 'Minuman']);

        $lowStockProduct = Product::create([
            'category_id' => $category->id,
            'code' => 'SHRT-001',
            'name' => 'Air Mineral Dus',
            'purchase_price' => 20000,
            'selling_price' => 28000,
            'stock' => 2,
            'min_stock' => 5,
            'unit' => 'dus',
            'is_active' => true,
        ]);

        $otherProduct = Product::create([
            'category_id' => $category->id,
            'code' => 'SHRT-002',
            'name' => 'Teh Gelas Karton',
            'purchase_price' => 15000,
            'selling_price' => 22000,
            'stock' => 30,
            'min_stock' => 5,
            'unit' => 'karton',
            'is_active' => true,
        ]);

        $inactiveProduct = Product::create([
            'category_id' => $category->id,
            'code' => 'SHRT-OFF',
            'name' => 'Produk Nonaktif',
            'purchase_price' => 5000,
            'selling_price' => 8000,
            'stock' => 1,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => false,
        ]);

        for ($i = 1; $i <= 10; $i++) {
            StockMovement::create([
                'product_id' => $lowStockProduct->id,
                'user_id' => $admin->id,
                'type' => 'in',
                'quantity' => 1,
                'stock_before' => $i,
                'stock_after' => $i + 1,
                'description' => "Mutasi Low {$i}",
            ]);
        }

        for ($i = 1; $i <= 8; $i++) {
            StockMovement::create([
                'product_id' => $otherProduct->id,
                'user_id' => $admin->id,
                'type' => 'in',
                'quantity' => 2,
                'stock_before' => $i,
                'stock_after' => $i + 2,
                'description' => "Mutasi Other {$i}",
            ]);
        }

        // Dashboard shortcut points to /stock?tab=in&product_id={id}
        $dashboardResponse = $this->actingAs($admin)->get('/dashboard');
        $dashboardResponse->assertOk()
            ->assertSee(route('stock.index', ['tab' => 'in', 'product_id' => $lowStockProduct->id]));

        // Navigating to /stock?tab=in&product_id={id} preselects the product on Barang Masuk tab
        // and does NOT filter Riwayat Pergerakan Stok or leak product_id into pagination URLs.
        $stockInShortcut = $this->actingAs($admin)->get("/stock?tab=in&product_id={$lowStockProduct->id}");
        $stockInShortcut->assertOk()
            ->assertSee("activeTab: 'in'", false)
            ->assertSee("inProductId: '{$lowStockProduct->id}'", false)
            ->assertSee('Riwayat Pergerakan Stok (18)')
            ->assertSee('Mutasi Other 8')
            ->assertDontSee('Reset Filter Riwayat')
            ->assertSee('tab=history&amp;page=2', false)
            ->assertDontSee("product_id={$lowStockProduct->id}", false);

        // Validation error old('product_id') takes precedence over query prefill
        $failedSubmitOther = $this->actingAs($admin)
            ->from("/stock?tab=in&product_id={$lowStockProduct->id}")
            ->followingRedirects()
            ->post('/stock/in', [
                '_stock_tab' => 'in',
                'product_id' => $otherProduct->id,
                'quantity' => 0,
            ]);

        $failedSubmitOther->assertOk()
            ->assertSee("activeTab: 'in'", false)
            ->assertSee("inProductId: '{$otherProduct->id}'", false);

        $failedSubmitEmpty = $this->actingAs($admin)
            ->from("/stock?tab=in&product_id={$lowStockProduct->id}")
            ->followingRedirects()
            ->post('/stock/in', [
                '_stock_tab' => 'in',
                'product_id' => '',
                'quantity' => 5,
            ]);

        $failedSubmitEmpty->assertOk()
            ->assertSee("activeTab: 'in'", false)
            ->assertSee("inProductId: ''", false);

        // Inactive or missing product_id is not preselected for Barang Masuk
        $this->actingAs($admin)
            ->get("/stock?tab=in&product_id={$inactiveProduct->id}")
            ->assertOk()
            ->assertSee("inProductId: ''", false);

        $this->actingAs($admin)
            ->get('/stock?tab=in&product_id=999999')
            ->assertOk()
            ->assertSee("inProductId: ''", false);

        // Explicit History filtering by product_id continues to work when tab=history or tab omitted
        $this->actingAs($admin)
            ->get("/stock?tab=history&product_id={$lowStockProduct->id}")
            ->assertOk()
            ->assertSee("activeTab: 'history'", false)
            ->assertSee("inProductId: ''", false)
            ->assertSee('Riwayat Pergerakan Stok (10)')
            ->assertDontSee('Mutasi Other 8');

        $this->actingAs($admin)
            ->get("/stock?product_id={$lowStockProduct->id}")
            ->assertOk()
            ->assertSee("activeTab: 'history'", false)
            ->assertSee("inProductId: ''", false)
            ->assertSee('Riwayat Pergerakan Stok (10)')
            ->assertDontSee('Mutasi Other 8');
    }
}
