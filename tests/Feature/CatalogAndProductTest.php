<?php

namespace Tests\Feature;

use App\Models\CashShift;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogAndProductTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_product_with_and_without_optional_image_and_unique_code_is_enforced(): void
    {
        Storage::fake('public');

        $admin = User::factory()->admin()->create();
        $category = Category::create([
            'name' => 'Minuman',
            'description' => 'Minuman siap saji',
        ]);

        $createPage = $this->actingAs($admin)->get('/products/create');
        $createPage->assertOk()
            ->assertSee('name="code"', false)
            ->assertSee('name="name"', false)
            ->assertSee('name="image"', false);
        $this->assertStringNotContainsString("\u{2014}", $createPage->getContent());

        // 1. Create product WITHOUT optional image
        $responseWithoutImage = $this->actingAs($admin)->post('/products', [
            'category_id' => $category->id,
            'code' => 'MNM-101',
            'name' => 'Air Mineral Botol',
            'purchase_price' => 2000,
            'selling_price' => 3500,
            'stock' => 24,
            'min_stock' => 5,
            'unit' => 'botol',
            'is_active' => '1',
        ]);

        $responseWithoutImage->assertRedirect('/products')
            ->assertSessionHas('success');

        $productNoImage = Product::where('code', 'MNM-101')->firstOrFail();
        $this->assertNull($productNoImage->image);
        $this->assertTrue($productNoImage->is_active);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'product_created',
        ]);

        // 2. Create product WITH optional image (TC-04)
        $image = UploadedFile::fake()->image('teh-kotak.png', 320, 320);

        $responseWithImage = $this->actingAs($admin)->post('/products', [
            'category_id' => $category->id,
            'code' => 'MNM-102',
            'name' => 'Teh Melati Dingin',
            'image' => $image,
            'purchase_price' => 3000,
            'selling_price' => 4500,
            'stock' => 15,
            'min_stock' => 4,
            'unit' => 'kotak',
            'is_active' => '1',
        ]);

        $responseWithImage->assertRedirect('/products')
            ->assertSessionHas('success');

        $productWithImage = Product::where('code', 'MNM-102')->firstOrFail();
        $this->assertNotNull($productWithImage->image);
        $this->assertStringStartsWith('products/', $productWithImage->image);
        Storage::disk('public')->assertExists($productWithImage->image);

        // /products shows both the placeholder SVG and the uploaded product image URL without em dashes
        $indexResponse = $this->actingAs($admin)->get('/products');
        $indexResponse->assertOk()
            ->assertSee('Air Mineral Botol')
            ->assertSee('Teh Melati Dingin')
            ->assertSee($productWithImage->imageUrl(), false);
        $this->assertStringNotContainsString("\u{2014}", $indexResponse->getContent());

        // 3. Duplicate product code is rejected (BR-02)
        $duplicateResponse = $this->actingAs($admin)
            ->from('/products/create')
            ->post('/products', [
                'category_id' => $category->id,
                'code' => 'MNM-101',
                'name' => 'Produk Duplikat',
                'purchase_price' => 1000,
                'selling_price' => 2000,
                'stock' => 10,
                'min_stock' => 2,
                'unit' => 'pcs',
            ]);

        $duplicateResponse->assertRedirect('/products/create')
            ->assertSessionHasErrors('code');
        $this->assertSame(2, Product::count());

        // 4. Negative prices, negative stock, negative min_stock, and invalid file types are rejected (BR-03, BR-04)
        $invalidResponse = $this->actingAs($admin)
            ->from('/products/create')
            ->post('/products', [
                'category_id' => $category->id,
                'code' => 'MNM-103',
                'name' => 'Produk Invalid',
                'image' => UploadedFile::fake()->create('dokumen.pdf', 100, 'application/pdf'),
                'purchase_price' => -500,
                'selling_price' => -100,
                'stock' => -3,
                'min_stock' => -1,
                'unit' => 'pcs',
            ]);

        $invalidResponse->assertRedirect('/products/create')
            ->assertSessionHasErrors(['image', 'purchase_price', 'selling_price', 'stock', 'min_stock']);
        $this->assertDatabaseMissing('products', ['code' => 'MNM-103']);
    }

    public function test_admin_can_remove_existing_product_image_on_update(): void
    {
        Storage::fake('public');

        $admin = User::factory()->admin()->create();
        $category = Category::create(['name' => 'Makanan']);

        $initialImage = UploadedFile::fake()->image('roti-awal.jpg', 240, 240);
        $this->actingAs($admin)->post('/products', [
            'category_id' => $category->id,
            'code' => 'MKN-201',
            'name' => 'Roti Keju',
            'image' => $initialImage,
            'purchase_price' => 3000,
            'selling_price' => 5000,
            'stock' => 12,
            'min_stock' => 3,
            'unit' => 'pcs',
        ])->assertRedirect('/products');

        $product = Product::where('code', 'MKN-201')->firstOrFail();
        $firstPath = $product->image;
        $this->assertNotNull($firstPath);
        Storage::disk('public')->assertExists($firstPath);

        $editPage = $this->actingAs($admin)->get("/products/{$product->id}/edit");
        $editPage->assertOk()
            ->assertSee('remove_image', false);
        $this->assertStringNotContainsString("\u{2014}", $editPage->getContent());

        // Replace image first and assert old image is deleted
        $replacementImage = UploadedFile::fake()->image('roti-baru.webp', 240, 240);
        $this->actingAs($admin)->put("/products/{$product->id}", [
            'category_id' => $category->id,
            'code' => 'MKN-201',
            'name' => 'Roti Keju Spesial',
            'image' => $replacementImage,
            'purchase_price' => 3500,
            'selling_price' => 5500,
            'stock' => 12,
            'min_stock' => 3,
            'unit' => 'pcs',
            'is_active' => '1',
        ])->assertRedirect('/products');

        $product->refresh();
        $secondPath = $product->image;
        $this->assertNotNull($secondPath);
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);

        // Now remove existing image using remove_image=1
        $this->actingAs($admin)->put("/products/{$product->id}", [
            'category_id' => $category->id,
            'code' => 'MKN-201',
            'name' => 'Roti Keju Tanpa Foto',
            'remove_image' => '1',
            'purchase_price' => 3500,
            'selling_price' => 5500,
            'stock' => 12,
            'min_stock' => 3,
            'unit' => 'pcs',
            'is_active' => '1',
        ])->assertRedirect('/products');

        $product->refresh();
        $this->assertNull($product->image);
        $this->assertNull($product->imageUrl());
        $this->assertSame('Roti Keju Tanpa Foto', $product->name);
        Storage::disk('public')->assertMissing($secondPath);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'product_updated',
        ]);
    }

    public function test_category_with_products_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();

        $categoriesPage = $this->actingAs($admin)->get('/categories');
        $categoriesPage->assertOk()
            ->assertSee('Kategori Produk');
        $this->assertStringNotContainsString("\u{2014}", $categoriesPage->getContent());

        // Admin can create and update categories
        $this->actingAs($admin)->post('/categories', [
            'name' => 'Alat Tulis',
            'description' => 'Buku dan pulpen',
        ])->assertRedirect('/categories');

        $usedCategory = Category::where('name', 'Alat Tulis')->firstOrFail();

        $this->actingAs($admin)->post('/categories', [
            'name' => 'Kategori Kosong',
            'description' => 'Akan dihapus',
        ])->assertRedirect('/categories');

        $emptyCategory = Category::where('name', 'Kategori Kosong')->firstOrFail();

        $this->actingAs($admin)->put("/categories/{$usedCategory->id}", [
            'name' => 'Alat Tulis Kantor',
            'description' => 'Perlengkapan tulis dan kantor',
        ])->assertRedirect('/categories');

        $this->assertDatabaseHas('categories', [
            'id' => $usedCategory->id,
            'name' => 'Alat Tulis Kantor',
        ]);

        // Attach a product to usedCategory
        Product::create([
            'category_id' => $usedCategory->id,
            'code' => 'ATK-010',
            'name' => 'Penggaris 30cm',
            'purchase_price' => 1500,
            'selling_price' => 2500,
            'stock' => 10,
            'min_stock' => 2,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        // Deleting category WITH products is blocked and flashes error
        $blockedDelete = $this->actingAs($admin)
            ->from('/categories')
            ->delete("/categories/{$usedCategory->id}");

        $blockedDelete->assertRedirect('/categories')
            ->assertSessionHas('error');

        $this->assertDatabaseHas('categories', [
            'id' => $usedCategory->id,
            'name' => 'Alat Tulis Kantor',
        ]);

        // Deleting empty category succeeds
        $allowedDelete = $this->actingAs($admin)
            ->from('/categories')
            ->delete("/categories/{$emptyCategory->id}");

        $allowedDelete->assertRedirect('/categories')
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('categories', [
            'id' => $emptyCategory->id,
        ]);
    }

    public function test_kasir_sees_only_active_products_and_cannot_mutate_products_or_categories(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir']);
        $category = Category::create(['name' => 'Snack']);

        $activeProduct = Product::create([
            'category_id' => $category->id,
            'code' => 'SNK-001',
            'name' => 'Biskuit Cokelat Aktif',
            'purchase_price' => 2000,
            'selling_price' => 3500,
            'stock' => 2,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $inactiveProduct = Product::create([
            'category_id' => $category->id,
            'code' => 'SNK-002',
            'name' => 'Wafer Lama Nonaktif',
            'purchase_price' => 2500,
            'selling_price' => 4000,
            'stock' => 10,
            'min_stock' => 2,
            'unit' => 'pcs',
            'is_active' => false,
        ]);

        // Kasir sees active products only, even if requesting ?status=all or ?status=inactive
        foreach (['/products', '/products?status=all', '/products?status=inactive'] as $url) {
            $response = $this->actingAs($kasir)->get($url);
            $response->assertOk()
                ->assertSee($activeProduct->name)
                ->assertSee('Stok Menipis')
                ->assertDontSee($inactiveProduct->name)
                ->assertDontSee('/products/create')
                ->assertDontSee("/products/{$activeProduct->id}/edit");
        }

        // Kasir is forbidden (403) from all product & category mutation routes
        $this->actingAs($kasir)->get('/products/create')->assertForbidden();
        $this->actingAs($kasir)->post('/products', [
            'category_id' => $category->id,
            'code' => 'SNK-999',
            'name' => 'Produk Ilegal',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => 5,
            'min_stock' => 1,
            'unit' => 'pcs',
        ])->assertForbidden();
        $this->actingAs($kasir)->get("/products/{$activeProduct->id}/edit")->assertForbidden();
        $this->actingAs($kasir)->put("/products/{$activeProduct->id}", [
            'category_id' => $category->id,
            'code' => $activeProduct->code,
            'name' => 'Diubah Kasir',
            'purchase_price' => 2000,
            'selling_price' => 3500,
            'stock' => 2,
            'min_stock' => 5,
            'unit' => 'pcs',
        ])->assertForbidden();
        $this->actingAs($kasir)->delete("/products/{$activeProduct->id}")->assertForbidden();

        $this->actingAs($kasir)->get('/categories')->assertForbidden();
        $this->actingAs($kasir)->post('/categories', ['name' => 'Kategori Ilegal'])->assertForbidden();
        $this->actingAs($kasir)->put("/categories/{$category->id}", ['name' => 'Ubah Ilegal'])->assertForbidden();
        $this->actingAs($kasir)->delete("/categories/{$category->id}")->assertForbidden();

        $this->assertDatabaseMissing('products', ['code' => 'SNK-999']);
        $this->assertDatabaseHas('products', ['id' => $activeProduct->id, 'name' => 'Biskuit Cokelat Aktif']);
    }

    public function test_product_with_history_is_soft_deactivated_and_hidden_from_pos_catalog(): void
    {
        Storage::fake('public');

        $admin = User::factory()->admin()->create();
        $kasir = User::factory()->create(['role' => 'kasir']);
        $category = Category::create(['name' => 'Katalog Uji']);

        // 1. Product referenced by a sale_item -> soft-deactivated instead of deleted
        $productWithSale = Product::create([
            'category_id' => $category->id,
            'code' => 'HIS-001',
            'name' => 'Produk Riwayat Penjualan',
            'purchase_price' => 4000,
            'selling_price' => 6000,
            'stock' => 8,
            'min_stock' => 2,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $shift = CashShift::create([
            'user_id' => $kasir->id,
            'opening_cash' => 100000,
            'opened_at' => now(),
            'status' => 'open',
        ]);

        $sale = Sale::create([
            'invoice_number' => 'INV-20261119-0099',
            'user_id' => $kasir->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => now(),
            'total_amount' => 6000,
            'status' => 'completed',
        ]);

        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $productWithSale->id,
            'product_name' => $productWithSale->name,
            'price' => 6000,
            'quantity' => 1,
            'subtotal' => 6000,
        ]);

        $this->actingAs($admin)
            ->followingRedirects()
            ->delete("/products/{$productWithSale->id}")
            ->assertOk()
            ->assertSee('Nonaktif')
            ->assertSee($productWithSale->name);

        $this->assertDatabaseHas('products', [
            'id' => $productWithSale->id,
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('sale_items', [
            'product_id' => $productWithSale->id,
            'sale_id' => $sale->id,
        ]);

        // 2. Product referenced by a stock_movement -> soft-deactivated instead of deleted
        $productWithStockHistory = Product::create([
            'category_id' => $category->id,
            'code' => 'HIS-002',
            'name' => 'Produk Riwayat Stok',
            'purchase_price' => 2500,
            'selling_price' => 4000,
            'stock' => 10,
            'min_stock' => 3,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        StockMovement::create([
            'product_id' => $productWithStockHistory->id,
            'user_id' => $admin->id,
            'type' => 'in',
            'quantity' => 10,
            'stock_before' => 0,
            'stock_after' => 10,
            'reason' => 'Stok awal',
        ]);

        $outcomeMovement = app(ProductService::class)->deleteOrDeactivate($productWithStockHistory, $admin);
        $this->assertSame('deactivated', $outcomeMovement);
        $this->assertDatabaseHas('products', [
            'id' => $productWithStockHistory->id,
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $productWithStockHistory->id,
        ]);

        // 3. Product WITHOUT any history -> permanently deleted (and optional image cleaned up)
        $removableImage = UploadedFile::fake()->image('hapus.png', 100, 100);
        $productWithoutHistory = app(ProductService::class)->create([
            'category_id' => $category->id,
            'code' => 'DEL-003',
            'name' => 'Produk Tanpa Riwayat',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => 5,
            'min_stock' => 1,
            'unit' => 'pcs',
        ], $removableImage, $admin);

        $removablePath = $productWithoutHistory->image;
        Storage::disk('public')->assertExists($removablePath);

        $outcomeDeleted = app(ProductService::class)->deleteOrDeactivate($productWithoutHistory, $admin);
        $this->assertSame('deleted', $outcomeDeleted);
        $this->assertDatabaseMissing('products', ['id' => $productWithoutHistory->id]);
        Storage::disk('public')->assertMissing($removablePath);

        // 4. Active catalog scope and Kasir catalog view exclude deactivated products
        $activeCatalogProduct = Product::create([
            'category_id' => $category->id,
            'code' => 'ACT-004',
            'name' => 'Produk Aktif Katalog',
            'purchase_price' => 3000,
            'selling_price' => 5000,
            'stock' => 20,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $activeCatalogIds = Product::query()->active()->pluck('id')->all();
        $this->assertContains($activeCatalogProduct->id, $activeCatalogIds);
        $this->assertNotContains($productWithSale->id, $activeCatalogIds);
        $this->assertNotContains($productWithStockHistory->id, $activeCatalogIds);

        $kasirCatalog = $this->actingAs($kasir)->get('/products');
        $kasirCatalog->assertOk()
            ->assertSee($activeCatalogProduct->name)
            ->assertDontSee($productWithSale->name)
            ->assertDontSee($productWithStockHistory->name);
    }

    public function test_product_filters_search_and_update_unique_code_rules_work(): void
    {
        $admin = User::factory()->admin()->create();
        $makanan = Category::create(['name' => 'Makanan']);
        $minuman = Category::create(['name' => 'Minuman']);

        $roti = Product::create([
            'category_id' => $makanan->id,
            'code' => 'FLT-001',
            'name' => 'Roti Bakar Keju',
            'purchase_price' => 3000,
            'selling_price' => 5000,
            'stock' => 2,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $kopi = Product::create([
            'category_id' => $minuman->id,
            'code' => 'FLT-002',
            'name' => 'Kopi Susu Botol',
            'purchase_price' => 4000,
            'selling_price' => 7000,
            'stock' => 25,
            'min_stock' => 5,
            'unit' => 'botol',
            'is_active' => true,
        ]);

        // Search by partial name (case-insensitive)
        $this->actingAs($admin)
            ->get('/products?search=kopi')
            ->assertOk()
            ->assertSee($kopi->name)
            ->assertDontSee($roti->name);

        // Filter by category + low stock
        $this->actingAs($admin)
            ->get("/products?category_id={$makanan->id}&stock_status=low")
            ->assertOk()
            ->assertSee($roti->name)
            ->assertDontSee($kopi->name);

        // Update rejecting duplicate code of another product
        $this->actingAs($admin)
            ->from("/products/{$roti->id}/edit")
            ->put("/products/{$roti->id}", [
                'category_id' => $makanan->id,
                'code' => 'FLT-002',
                'name' => 'Roti Bakar Keju',
                'purchase_price' => 3000,
                'selling_price' => 5000,
                'stock' => 2,
                'min_stock' => 5,
                'unit' => 'pcs',
            ])
            ->assertRedirect("/products/{$roti->id}/edit")
            ->assertSessionHasErrors('code');

        // Updating while keeping its own code succeeds
        $this->actingAs($admin)
            ->put("/products/{$roti->id}", [
                'category_id' => $makanan->id,
                'code' => 'FLT-001',
                'name' => 'Roti Bakar Keju Spesial',
                'purchase_price' => 3200,
                'selling_price' => 5500,
                'stock' => 10,
                'min_stock' => 5,
                'unit' => 'pcs',
                'is_active' => '1',
            ])
            ->assertRedirect('/products')
            ->assertSessionHas('success');

        $this->assertDatabaseHas('products', [
            'id' => $roti->id,
            'code' => 'FLT-001',
            'name' => 'Roti Bakar Keju Spesial',
            'stock' => 10,
        ]);
    }

    public function test_products_index_avoids_n_plus_one_history_queries_and_uses_with_exists_attributes(): void
    {
        $admin = User::factory()->admin()->create();
        $kasir = User::factory()->create(['role' => 'kasir']);
        $category = Category::create(['name' => 'Uji Kueri']);

        $products = [];
        for ($i = 1; $i <= 12; $i++) {
            $products[$i] = Product::create([
                'category_id' => $category->id,
                'code' => sprintf('QRY-%03d', $i),
                'name' => "Produk Kueri {$i}",
                'purchase_price' => 1000,
                'selling_price' => 2000,
                'stock' => 10,
                'min_stock' => 2,
                'unit' => 'pcs',
                'is_active' => true,
            ]);
        }

        $shift = CashShift::create([
            'user_id' => $kasir->id,
            'opening_cash' => 50000,
            'opened_at' => now(),
            'status' => 'open',
        ]);

        $sale = Sale::create([
            'invoice_number' => 'INV-20261119-0777',
            'user_id' => $kasir->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => now(),
            'total_amount' => 2000,
            'status' => 'completed',
        ]);

        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $products[1]->id,
            'product_name' => $products[1]->name,
            'price' => 2000,
            'quantity' => 1,
            'subtotal' => 2000,
        ]);

        StockMovement::create([
            'product_id' => $products[2]->id,
            'user_id' => $admin->id,
            'type' => 'in',
            'quantity' => 10,
            'stock_before' => 0,
            'stock_after' => 10,
            'reason' => 'Stok awal',
        ]);

        // 1. Eager-loaded withExists attributes eliminate extra queries on repeated hasHistory() calls
        $loaded = Product::query()
            ->whereIn('id', [$products[1]->id, $products[2]->id, $products[3]->id])
            ->withExists(['saleItems', 'stockMovements'])
            ->get()
            ->keyBy('id');

        DB::flushQueryLog();
        DB::enableQueryLog();

        for ($call = 0; $call < 4; $call++) {
            $this->assertTrue($loaded[$products[1]->id]->hasHistory());
            $this->assertTrue($loaded[$products[2]->id]->hasHistory());
            $this->assertFalse($loaded[$products[3]->id]->hasHistory());
        }

        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        // 2. Admin GET /products with 12 rows does not trigger per-row N+1 exists queries
        $this->actingAs($admin);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->get('/products');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk()
            ->assertSee('Nonaktifkan')
            ->assertSee('Hapus');

        $this->assertLessThanOrEqual(
            12,
            count($queries),
            'Expected bounded query count on /products without N+1 hasHistory() queries, got '.count($queries)
        );
    }

    public function test_products_filter_bar_has_non_overflowing_responsive_layout_for_admin_and_kasir(): void
    {
        $admin = User::factory()->admin()->create();
        $kasir = User::factory()->create(['role' => 'kasir']);

        $adminHtml = $this->actingAs($admin)
            ->get('/products?search=kopi')
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<section aria-label="Filter produk"[^>]*>.*?<\/section>/s', $adminHtml);
        preg_match('/<section aria-label="Filter produk"[^>]*>.*?<\/section>/s', $adminHtml, $adminMatch);
        $adminFilterSection = $adminMatch[0] ?? '';

        $this->assertStringNotContainsString('lg:col-span-1 ', $adminFilterSection);
        $this->assertStringContainsString('sm:col-span-2 lg:col-span-2', $adminFilterSection);
        $this->assertStringContainsString('sm:col-span-2 lg:col-span-12 flex flex-wrap', $adminFilterSection);

        $kasirHtml = $this->actingAs($kasir)
            ->get('/products?search=kopi')
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<section aria-label="Filter produk"[^>]*>.*?<\/section>/s', $kasirHtml);
        preg_match('/<section aria-label="Filter produk"[^>]*>.*?<\/section>/s', $kasirHtml, $kasirMatch);
        $kasirFilterSection = $kasirMatch[0] ?? '';

        $this->assertStringNotContainsString('lg:col-span-2 flex', $kasirFilterSection);
        $this->assertStringContainsString('sm:col-span-2 lg:col-span-12 flex flex-wrap', $kasirFilterSection);
    }

    public function test_catalog_index_guards_array_query_params_and_preserves_literal_zero_search(): void
    {
        $admin = User::factory()->admin()->create();
        $kasir = User::factory()->create(['role' => 'kasir']);

        $zeroCategory = Category::create(['name' => 'Kategori 0']);
        $otherCategory = Category::create(['name' => 'Elektronik']);

        $zeroProduct = Product::create([
            'category_id' => $zeroCategory->id,
            'code' => '001',
            'name' => 'Produk Nol',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => 2,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $otherProduct = Product::create([
            'category_id' => $otherCategory->id,
            'code' => 'ABC-1',
            'name' => 'Teh Manis',
            'purchase_price' => 2000,
            'selling_price' => 3500,
            'stock' => 20,
            'min_stock' => 5,
            'unit' => 'botol',
            'is_active' => true,
        ]);

        // Array query parameters must not trigger HTTP 500 Array to string conversion
        $malformedUrls = [
            '/products?search[]=foo',
            '/products?q[]=foo',
            '/products?category_id[]=1',
            '/products?stock_status[]=low',
            '/products?status[]=active',
            '/products?search[]=foo&q[]=bar&category_id[]=1&stock_status[]=low&status[]=active',
            '/products?category_id=99999999999999999999',
        ];

        foreach ($malformedUrls as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
            $this->actingAs($kasir)->get($url)->assertOk();
        }

        $this->actingAs($admin)
            ->get('/categories?search[]=foo')
            ->assertOk()
            ->assertSee('Kategori 0')
            ->assertSee('Elektronik');

        // Literal '0' search must be preserved on both /products and /categories
        $productZeroSearch = $this->actingAs($admin)->get('/products?search=0');
        $productZeroSearch->assertOk()
            ->assertSee($zeroProduct->name)
            ->assertDontSee($otherProduct->name)
            ->assertSee('value="0"', false)
            ->assertSee('Reset')
            ->assertSee('search=0', false);

        $categoryZeroSearch = $this->actingAs($admin)->get('/categories?search=0');
        $categoryZeroSearch->assertOk()
            ->assertSee('Kategori 0')
            ->assertDontSee('Elektronik')
            ->assertSee('value="0"', false)
            ->assertSee('Reset');
    }

    public function test_product_store_and_update_reject_stock_and_min_stock_above_int32_max(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::create(['name' => 'Sembako']);

        $storeOverflow = $this->actingAs($admin)
            ->from('/products/create')
            ->post('/products', [
                'category_id' => $category->id,
                'code' => 'OVR-001',
                'name' => 'Produk Overflow',
                'purchase_price' => 1000,
                'selling_price' => 2000,
                'stock' => 2147483648,
                'min_stock' => 2147483648,
                'unit' => 'pcs',
            ]);

        $storeOverflow->assertRedirect('/products/create')
            ->assertSessionHasErrors(['stock', 'min_stock']);
        $this->assertDatabaseMissing('products', ['code' => 'OVR-001']);

        $product = Product::create([
            'category_id' => $category->id,
            'code' => 'OVR-002',
            'name' => 'Produk Aman',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => 10,
            'min_stock' => 2,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $updateOverflow = $this->actingAs($admin)
            ->from("/products/{$product->id}/edit")
            ->put("/products/{$product->id}", [
                'category_id' => $category->id,
                'code' => 'OVR-002',
                'name' => 'Produk Aman',
                'purchase_price' => 1000,
                'selling_price' => 2000,
                'stock' => 2147483648,
                'min_stock' => 2147483648,
                'unit' => 'pcs',
            ]);

        $updateOverflow->assertRedirect("/products/{$product->id}/edit")
            ->assertSessionHasErrors(['stock', 'min_stock']);

        $product->refresh();
        $this->assertSame(10, $product->stock);
        $this->assertSame(2, $product->min_stock);
    }

    public function test_non_numeric_product_and_category_route_parameters_return_404(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/products/abc/edit')->assertNotFound();
        $this->actingAs($admin)->put('/products/abc', [])->assertNotFound();
        $this->actingAs($admin)->delete('/products/abc')->assertNotFound();

        $this->actingAs($admin)->put('/categories/abc', [])->assertNotFound();
        $this->actingAs($admin)->delete('/categories/abc')->assertNotFound();
    }
}
