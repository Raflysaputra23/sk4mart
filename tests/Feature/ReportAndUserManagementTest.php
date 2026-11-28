<?php

namespace Tests\Feature;

use App\Models\CashShift;
use App\Models\Category;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StoreSetting;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\ReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportAndUserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_kasir_see_role_appropriate_dashboards_with_real_metrics(): void
    {
        StoreSetting::current();

        $admin = User::factory()->admin()->create(['name' => 'Admin Utama']);
        $kasirA = User::factory()->create(['name' => 'Kasir Satu', 'role' => 'kasir']);
        $kasirB = User::factory()->create(['name' => 'Kasir Dua', 'role' => 'kasir']);

        $category = Category::create(['name' => 'Minuman', 'description' => 'Minuman dingin']);

        $lowStockProduct = Product::create([
            'category_id' => $category->id,
            'code' => 'MNM-LOW',
            'name' => 'Teh Botol Sosro',
            'purchase_price' => 2500,
            'selling_price' => 4000,
            'stock' => 3,
            'min_stock' => 5,
            'unit' => 'botol',
            'is_active' => true,
        ]);

        $healthyProduct = Product::create([
            'category_id' => $category->id,
            'code' => 'MNM-OK',
            'name' => 'Air Mineral 600ml',
            'purchase_price' => 2000,
            'selling_price' => 3500,
            'stock' => 30,
            'min_stock' => 5,
            'unit' => 'botol',
            'is_active' => true,
        ]);

        Product::create([
            'category_id' => $category->id,
            'code' => 'MNM-OFF',
            'name' => 'Produk Nonaktif Stok Minim',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => 0,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => false,
        ]);

        $shiftA = CashShift::create([
            'user_id' => $kasirA->id,
            'opening_cash' => 100000,
            'opened_at' => now()->subHours(2),
            'status' => 'open',
        ]);

        $shiftB = CashShift::create([
            'user_id' => $kasirB->id,
            'opening_cash' => 50000,
            'opened_at' => now()->subHours(3),
            'status' => 'open',
        ]);

        $this->createCompletedSale($kasirA, $shiftA, $healthyProduct, 2, 'cash', 'INV-DASH-001', now(), now());
        $this->createCompletedSale($kasirB, $shiftB, $lowStockProduct, 3, 'qris', 'INV-DASH-002', now(), now());
        $this->createPendingSale($kasirA, $shiftA, $healthyProduct, 1, 'cash', 'INV-DASH-PEND', now());

        DB::enableQueryLog();
        DB::flushQueryLog();

        $adminResponse = $this->actingAs($admin)->get('/dashboard');

        $adminQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $adminResponse->assertOk()
            ->assertSee('Selamat datang, Admin Utama')
            ->assertSee('Admin')
            ->assertSee('Rp 19.000')
            ->assertSee('2')
            ->assertSee('Teh Botol Sosro')
            ->assertDontSee('Produk Nonaktif Stok Minim')
            ->assertSee('INV-DASH-001')
            ->assertSee('INV-DASH-002')
            ->assertSee('admin-revenue-chart', false)
            ->assertDontSee('Segera');

        $this->assertLessThanOrEqual(25, $adminQueries, "Dashboard Admin query count too high: {$adminQueries}");

        $kasirResponse = $this->actingAs($kasirA)->get('/dashboard');
        $kasirResponse->assertOk()
            ->assertSee('Selamat datang, Kasir Satu')
            ->assertSee('Kasir')
            ->assertSee('Buka Layar POS')
            ->assertSee('Shift Aktif')
            ->assertSee('Rp 7.000')
            ->assertSee('INV-DASH-001')
            ->assertSee('INV-DASH-PEND')
            ->assertDontSee('INV-DASH-002')
            ->assertDontSee('Teh Botol Sosro')
            ->assertDontSee('admin-revenue-chart', false);
    }

    public function test_admin_reports_filter_completed_sales_by_paid_at_kasir_and_method(): void
    {
        StoreSetting::current();

        $admin = User::factory()->admin()->create();
        $kasirA = User::factory()->create(['name' => 'Kasir Alpha', 'role' => 'kasir']);
        $kasirB = User::factory()->create(['name' => 'Kasir Beta', 'role' => 'kasir']);
        $category = Category::create(['name' => 'Makanan']);

        $roti = Product::create([
            'category_id' => $category->id,
            'code' => 'MKN-01',
            'name' => 'Roti Keju',
            'purchase_price' => 3000,
            'selling_price' => 5000,
            'stock' => 20,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $kopi = Product::create([
            'category_id' => $category->id,
            'code' => 'MKN-02',
            'name' => 'Kopi Susu',
            'purchase_price' => 4000,
            'selling_price' => 7000,
            'stock' => 2,
            'min_stock' => 5,
            'unit' => 'gelas',
            'is_active' => true,
        ]);

        $shiftA = CashShift::create([
            'user_id' => $kasirA->id,
            'opening_cash' => 50000,
            'opened_at' => now()->subDays(5),
            'status' => 'open',
        ]);

        $shiftB = CashShift::create([
            'user_id' => $kasirB->id,
            'opening_cash' => 50000,
            'opened_at' => now()->subHours(2),
            'status' => 'open',
        ]);

        $fiveDaysAgo = now()->subDays(5);
        $today = now();

        // Penjualan QRIS tunda masuk omzet hari bayar bukan 5 hari lalu
        $this->createCompletedSale($kasirA, $shiftA, $roti, 2, 'qris', 'INV-REP-DEFERRED', $fiveDaysAgo, $today);

        // Penjualan tunai hari ini oleh Kasir B
        $this->createCompletedSale($kasirB, $shiftB, $kopi, 3, 'cash', 'INV-REP-CASH', $today, $today);

        // Transaksi pending hari ini masuk ringkasan pending bukan omzet selesai
        $this->createPendingSale($kasirA, $shiftA, $roti, 4, 'cash', 'INV-REP-PENDING', $today);

        // Transaksi batal hari ini masuk ringkasan batal bukan omzet selesai
        $cancelledSale = Sale::create([
            'invoice_number' => 'INV-REP-CANCEL',
            'user_id' => $kasirA->id,
            'cash_shift_id' => $shiftA->id,
            'transaction_date' => $today,
            'total_amount' => 10000,
            'status' => 'cancelled',
            'cancelled_by' => $admin->id,
            'cancelled_at' => $today,
            'cancellation_reason' => 'Salah input',
        ]);
        SaleItem::create([
            'sale_id' => $cancelledSale->id,
            'product_id' => $roti->id,
            'product_name' => $roti->name,
            'price' => 5000,
            'quantity' => 2,
            'subtotal' => 10000,
        ]);
        Payment::create([
            'sale_id' => $cancelledSale->id,
            'method' => 'cash',
            'amount_paid' => 10000,
            'change_amount' => 0,
            'payment_status' => 'refunded',
            'paid_at' => $today,
        ]);

        /** @var ReportService $reportService */
        $reportService = app(ReportService::class);

        $todayReport = $reportService->build(['period' => 'today']);
        $this->assertEquals(31000.0, $todayReport['total_revenue']);
        $this->assertSame(2, $todayReport['completed_count']);
        $this->assertEquals(15500.0, $todayReport['average_transaction']);
        $this->assertEquals(21000.0, $todayReport['cash_revenue']);
        $this->assertEquals(10000.0, $todayReport['qris_revenue']);
        // Laba kotor: (5000-3000)*2 + (7000-4000)*3 = 13000
        $this->assertEquals(13000.0, $todayReport['gross_profit_estimate']);
        $this->assertSame(1, $todayReport['pending_summary']['count']);
        $this->assertEquals(20000.0, $todayReport['pending_summary']['total_amount']);
        $this->assertSame(1, $todayReport['cancelled_summary']['count']);
        $this->assertEquals(10000.0, $todayReport['cancelled_summary']['total_amount']);
        $this->assertSame(2, $todayReport['stock_summary']['active_count']);
        $this->assertSame(1, $todayReport['stock_summary']['low_stock_count']);

        // Rentang 5 hari lalu tidak menyertakan transaksi tunda yang dibayar hari ini
        $fiveDaysReport = $reportService->build([
            'period' => 'custom',
            'start_date' => $fiveDaysAgo->format('Y-m-d'),
            'end_date' => $fiveDaysAgo->format('Y-m-d'),
        ]);
        $this->assertSame(0, $fiveDaysReport['completed_count']);
        $this->assertEquals(0.0, $fiveDaysReport['total_revenue']);

        // Kasir dilarang membuka halaman laporan
        $this->actingAs($kasirA)->get('/reports')->assertForbidden();

        // Filter laporan admin menurut periode, user_id, dan metode bayar
        $this->actingAs($admin)
            ->get('/reports?period=today&user_id='.$kasirA->id.'&method=qris')
            ->assertOk()
            ->assertSee('INV-REP-DEFERRED')
            ->assertSee('Rp 10.000')
            ->assertDontSee('INV-REP-CASH')
            ->assertDontSee('INV-REP-PENDING');

        // Query array tidak valid tidak memicu error 500
        $this->actingAs($admin)
            ->get('/reports?period[]=today&start_date[]=bad&end_date=not-a-date&user_id[]=1&method[]=qris')
            ->assertOk();
    }

    public function test_admin_reports_paginate_top_products_and_completed_transactions_at_10_per_page_without_affecting_exports(): void
    {
        StoreSetting::current();

        $admin = User::factory()->admin()->create();
        $kasir = User::factory()->create(['name' => 'Kasir Paginasi', 'role' => 'kasir']);
        $category = Category::create(['name' => 'Kebutuhan']);

        $shift = CashShift::create([
            'user_id' => $kasir->id,
            'opening_cash' => 100000,
            'opened_at' => now()->subHours(2),
            'status' => 'open',
        ]);

        $dayStart = now()->startOfDay();
        $sales = [];

        for ($i = 1; $i <= 12; $i++) {
            $num = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $product = Product::create([
                'category_id' => $category->id,
                'code' => "PRD-P{$num}",
                'name' => "Produk Urut {$num}",
                'purchase_price' => 1000,
                'selling_price' => 2000,
                'stock' => 50,
                'min_stock' => 5,
                'unit' => 'pcs',
                'is_active' => true,
            ]);

            $qty = 13 - $i;
            $paidAt = $dayStart->copy()->addMinutes($i);

            $sales[$i] = $this->createCompletedSale(
                $kasir,
                $shift,
                $product,
                $qty,
                'cash',
                "INV-PAG-{$num}",
                $paidAt,
                $paidAt
            );
        }

        // Halaman 1: Produk Terlaris 01..10, Transaksi Lunas 12..03, ringkasan tetap 12 transaksi
        $page1Response = $this->actingAs($admin)->get('/reports?period=today')->assertOk();
        $page1Html = $page1Response->getContent();
        $this->assertStringContainsString('12 transaksi selesai', $page1Html);

        $topSection1 = Str::between($page1Html, 'id="produk-terlaris"', 'id="rincian-transaksi"');
        $txSection1 = Str::after($page1Html, 'id="rincian-transaksi"');

        $this->assertStringContainsString('Menampilkan 1-10 dari 12 produk', $topSection1);
        $this->assertStringContainsString('Produk Urut 01', $topSection1);
        $this->assertStringContainsString('Produk Urut 10', $topSection1);
        $this->assertStringNotContainsString('Produk Urut 11', $topSection1);
        $this->assertStringNotContainsString('Produk Urut 12', $topSection1);
        $this->assertStringContainsString('top_page=2', $topSection1);

        $this->assertStringContainsString('Menampilkan 1-10 dari 12 transaksi', $txSection1);
        $this->assertStringContainsString('INV-PAG-12', $txSection1);
        $this->assertStringContainsString('INV-PAG-03', $txSection1);
        $this->assertStringNotContainsString('INV-PAG-02', $txSection1);
        $this->assertStringNotContainsString('INV-PAG-01', $txSection1);
        $this->assertStringContainsString('tx_page=2', $txSection1);
        $this->assertStringContainsString(route('transactions.show', $sales[12]), $txSection1);

        // Halaman 2 kedua tabel saling mempertahankan query halaman masing-masing dan filter
        $page2Response = $this->actingAs($admin)->get('/reports?period=today&top_page=2&tx_page=2')->assertOk();
        $page2Html = $page2Response->getContent();
        $this->assertStringContainsString('12 transaksi selesai', $page2Html);

        $topSection2 = Str::between($page2Html, 'id="produk-terlaris"', 'id="rincian-transaksi"');
        $txSection2 = Str::after($page2Html, 'id="rincian-transaksi"');

        $this->assertStringContainsString('Menampilkan 11-12 dari 12 produk', $topSection2);
        $this->assertStringContainsString('Produk Urut 11', $topSection2);
        $this->assertStringContainsString('Produk Urut 12', $topSection2);
        $this->assertStringNotContainsString('Produk Urut 01', $topSection2);
        $this->assertStringContainsString('tx_page=2', $topSection2);

        $this->assertStringContainsString('Menampilkan 11-12 dari 12 transaksi', $txSection2);
        $this->assertStringContainsString('INV-PAG-02', $txSection2);
        $this->assertStringContainsString('INV-PAG-01', $txSection2);
        $this->assertStringNotContainsString('INV-PAG-12', $txSection2);
        $this->assertStringContainsString('top_page=2', $txSection2);
        $this->assertStringContainsString(route('transactions.show', $sales[1]), $txSection2);

        // Parameter halaman tidak valid atau melewati batas akhir tetap aman (tidak 500)
        $this->actingAs($admin)->get('/reports?period=today&top_page[]=2&tx_page=abc')->assertOk();
        $outOfRangeHtml = $this->actingAs($admin)->get('/reports?period=today&top_page=99&tx_page=99')->assertOk()->getContent();
        $this->assertStringContainsString('Tidak ada data pada halaman ini', $outOfRangeHtml);
        $this->assertStringContainsString('Tidak ada transaksi pada halaman ini', $outOfRangeHtml);
        $this->assertStringContainsString('top_page=1', $outOfRangeHtml);
        $this->assertStringContainsString('tx_page=1', $outOfRangeHtml);

        // Ekspor PDF dan Excel tetap lengkap 12 data (tidak terpotong pagination 10/halaman)
        $exportReport = app(ReportService::class)->build(['period' => 'today']);
        $this->assertIsArray($exportReport['top_products']);
        $this->assertCount(12, $exportReport['top_products']);
        $this->assertCount(12, $exportReport['transactions']);

        $this->actingAs($admin)->get('/reports/pdf?period=today')->assertOk();
        $this->actingAs($admin)->get('/reports/excel?period=today')->assertOk();
    }

    public function test_admin_can_export_report_to_pdf_and_xlsx(): void
    {
        StoreSetting::current();

        $admin = User::factory()->admin()->create();
        $kasir = User::factory()->create(['role' => 'kasir']);
        $category = Category::create(['name' => 'Alat Tulis']);
        $product = Product::create([
            'category_id' => $category->id,
            'code' => 'ATK-01',
            'name' => 'Buku Tulis',
            'purchase_price' => 3000,
            'selling_price' => 5000,
            'stock' => 15,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        $shift = CashShift::create([
            'user_id' => $kasir->id,
            'opening_cash' => 50000,
            'opened_at' => now()->subHour(),
            'status' => 'open',
        ]);
        $this->createCompletedSale($kasir, $shift, $product, 2, 'cash', 'INV-EXP-001', now(), now());

        $this->actingAs($kasir)->get('/reports/pdf')->assertForbidden();
        $this->actingAs($kasir)->get('/reports/excel')->assertForbidden();

        $pdfResponse = $this->actingAs($admin)->get('/reports/pdf?period=today');
        $pdfResponse->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $pdfResponse->getContent());

        $excelResponse = $this->actingAs($admin)->get('/reports/excel?period=today');
        $excelResponse->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $excelResponse->headers->get('Content-Type')
        );
        $file = $excelResponse->baseResponse->getFile();
        $bytes = file_get_contents($file->getPathname());
        $this->assertNotFalse($bytes);
        $this->assertStringStartsWith("PK\x03\x04", $bytes);
    }

    public function test_admin_can_create_kasir_toggle_active_and_reset_password(): void
    {
        $admin = User::factory()->admin()->create(['username' => 'admin_utama']);
        $kasir = User::factory()->create(['username' => 'kasir_biasa', 'role' => 'kasir']);

        $this->actingAs($kasir)->get('/users')->assertForbidden();
        $this->actingAs($kasir)->get('/users/create')->assertForbidden();
        $this->actingAs($kasir)->post('/users', [])->assertForbidden();

        $this->actingAs($admin)->get('/users')->assertOk();
        $this->actingAs($admin)->get('/users/create')->assertOk();

        $createResponse = $this->actingAs($admin)->post('/users', [
            'name' => 'Rina Kasir Baru',
            'username' => 'rina.kasir',
            'email' => 'rina@sk4mart.local',
            'role' => 'kasir',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
            'is_active' => '1',
        ]);
        $createResponse->assertRedirect('/users');

        $created = User::query()->where('username', 'rina.kasir')->firstOrFail();
        $this->assertSame('kasir', $created->role);
        $this->assertTrue($created->is_active);
        $this->assertTrue(Hash::check('rahasia123', $created->password));
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'user_created',
        ]);

        // Nonaktifkan kasir yang baru dibuat
        $this->actingAs($admin)->get(route('users.edit', $created))->assertOk();
        $this->actingAs($admin)->put(route('users.update', $created), [
            'name' => 'Rina Kasir Baru',
            'username' => 'rina.kasir',
            'email' => 'rina@sk4mart.local',
            'role' => 'kasir',
            'is_active' => '0',
        ])->assertRedirect('/users');

        $created->refresh();
        $this->assertFalse($created->is_active);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'user_updated',
        ]);

        // Aktifkan kembali lalu reset password
        $this->actingAs($admin)->put(route('users.update', $created), [
            'name' => 'Rina Kasir Baru',
            'username' => 'rina.kasir',
            'email' => 'rina@sk4mart.local',
            'role' => 'kasir',
            'is_active' => '1',
        ])->assertRedirect('/users');

        $this->actingAs($admin)->post(route('users.reset-password', $created), [
            'password' => 'baru98765',
            'password_confirmation' => 'baru98765',
        ])->assertRedirect(route('users.edit', $created));

        $created->refresh();
        $this->assertTrue(Hash::check('baru98765', $created->password));
        $this->assertFalse(Hash::check('rahasia123', $created->password));
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'user_password_reset',
        ]);

        // Pastikan login berhasil dengan password baru
        $this->post('/logout');
        $this->post('/login', [
            'username' => 'rina.kasir',
            'password' => 'baru98765',
        ])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($created);
    }

    public function test_last_active_admin_cannot_be_deactivated_or_demoted(): void
    {
        $soleAdmin = User::factory()->admin()->create([
            'name' => 'Admin Tunggal',
            'username' => 'admin_tunggal',
            'is_active' => true,
        ]);

        // Admin nonaktif tidak dihitung sebagai admin aktif
        User::factory()->admin()->inactive()->create([
            'username' => 'admin_nonaktif',
        ]);

        // Menonaktifkan admin aktif terakhir harus gagal
        $this->actingAs($soleAdmin)
            ->from(route('users.edit', $soleAdmin))
            ->put(route('users.update', $soleAdmin), [
                'name' => 'Admin Tunggal',
                'username' => 'admin_tunggal',
                'role' => 'admin',
                'is_active' => '0',
            ])
            ->assertRedirect(route('users.edit', $soleAdmin))
            ->assertSessionHasErrors('is_active');

        $soleAdmin->refresh();
        $this->assertTrue($soleAdmin->is_active);
        $this->assertSame('admin', $soleAdmin->role);

        // Menurunkan peran admin aktif terakhir ke kasir harus gagal
        $this->actingAs($soleAdmin)
            ->from(route('users.edit', $soleAdmin))
            ->put(route('users.update', $soleAdmin), [
                'name' => 'Admin Tunggal',
                'username' => 'admin_tunggal',
                'role' => 'kasir',
                'is_active' => '1',
            ])
            ->assertRedirect(route('users.edit', $soleAdmin))
            ->assertSessionHasErrors('role');

        $soleAdmin->refresh();
        $this->assertTrue($soleAdmin->is_active);
        $this->assertSame('admin', $soleAdmin->role);

        // Menambah admin aktif kedua mengizinkan pembaruan admin tersebut
        $secondAdmin = User::factory()->admin()->create([
            'username' => 'admin_kedua',
            'is_active' => true,
        ]);

        $this->actingAs($soleAdmin)
            ->put(route('users.update', $secondAdmin), [
                'name' => $secondAdmin->name,
                'username' => $secondAdmin->username,
                'role' => 'kasir',
                'is_active' => '1',
            ])
            ->assertRedirect('/users');

        $secondAdmin->refresh();
        $this->assertSame('kasir', $secondAdmin->role);

        // Kini soleAdmin kembali menjadi admin aktif terakhir dan terlindungi
        $this->actingAs($soleAdmin)
            ->from(route('users.edit', $soleAdmin))
            ->put(route('users.update', $soleAdmin), [
                'name' => 'Admin Tunggal',
                'username' => 'admin_tunggal',
                'role' => 'admin',
                'is_active' => '0',
            ])
            ->assertSessionHasErrors('is_active');

        $soleAdmin->refresh();
        $this->assertTrue($soleAdmin->is_active);
    }

    public function test_activity_logs_page_shows_recorded_user_actions_for_admin_only(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Admin Audit']);
        $kasir = User::factory()->create(['name' => 'Kasir Audit', 'role' => 'kasir']);

        ActivityLogger::log($admin, 'store_setting_updated', 'Memperbarui pengaturan toko SK4MART.', '127.0.0.1');
        ActivityLogger::log($kasir, 'sale_completed', 'Menyelesaikan transaksi INV-LOG-001.', '127.0.0.1');

        $this->get('/activity-logs')->assertRedirect('/login');
        $this->actingAs($kasir)->get('/activity-logs')->assertForbidden();

        $this->actingAs($admin)
            ->get('/activity-logs')
            ->assertOk()
            ->assertSee('Memperbarui pengaturan toko SK4MART.')
            ->assertSee('Menyelesaikan transaksi INV-LOG-001.')
            ->assertSee('Admin Audit')
            ->assertSee('Kasir Audit');

        $this->actingAs($admin)
            ->get('/activity-logs?user_id='.$kasir->id.'&activity=sale_completed&search=INV-LOG-001')
            ->assertOk()
            ->assertSee('Menyelesaikan transaksi INV-LOG-001.')
            ->assertDontSee('Memperbarui pengaturan toko SK4MART.');

        // Proteksi parameter query tidak valid
        $this->actingAs($admin)
            ->get('/activity-logs?user_id[]=1&activity[]=sale_completed&search[]=abc&start_date=invalid')
            ->assertOk();
    }

    public function test_users_index_displays_validation_error_banner_when_last_active_admin_toggle_is_rejected(): void
    {
        $soleAdmin = User::factory()->admin()->create([
            'name' => 'Admin Terakhir',
            'username' => 'admin_terakhir',
            'is_active' => true,
        ]);

        // Simulasi klik toggle status langsung setelah kehilangan admin aktif lain
        $response = $this->actingAs($soleAdmin)
            ->from(route('users.index'))
            ->put(route('users.update', $soleAdmin), [
                'name' => $soleAdmin->name,
                'username' => $soleAdmin->username,
                'email' => $soleAdmin->email,
                'role' => 'admin',
                'is_active' => '0',
            ]);

        $response->assertRedirect(route('users.index'))
            ->assertSessionHasErrors('is_active');

        $redirectedPage = $this->actingAs($soleAdmin)
            ->from(route('users.index'))
            ->followingRedirects()
            ->put(route('users.update', $soleAdmin), [
                'name' => $soleAdmin->name,
                'username' => $soleAdmin->username,
                'email' => $soleAdmin->email,
                'role' => 'admin',
                'is_active' => '0',
            ]);

        $redirectedPage->assertOk()
            ->assertSee('role="alert"', false)
            ->assertSee('Admin aktif terakhir tidak dapat dinonaktifkan atau diubah perannya menjadi Kasir.');

        $soleAdmin->refresh();
        $this->assertTrue($soleAdmin->is_active);
        $this->assertSame('admin', $soleAdmin->role);
    }

    public function test_sales_and_sale_items_foreign_keys_have_btree_indexes(): void
    {
        $salesIndexes = collect(DB::select("
            SELECT indexname, indexdef
            FROM pg_indexes
            WHERE schemaname = current_schema() AND tablename = 'sales'
        "));

        $saleItemsIndexes = collect(DB::select("
            SELECT indexname, indexdef
            FROM pg_indexes
            WHERE schemaname = current_schema() AND tablename = 'sale_items'
        "));

        $this->assertTrue(
            $salesIndexes->contains(fn ($idx): bool => str_contains((string) $idx->indexdef, 'USING btree (cash_shift_id)')),
            'Expected B-tree index on sales(cash_shift_id).'
        );
        $this->assertTrue(
            $saleItemsIndexes->contains(fn ($idx): bool => str_contains((string) $idx->indexdef, 'USING btree (sale_id)')),
            'Expected B-tree index on sale_items(sale_id).'
        );
        $this->assertTrue(
            $saleItemsIndexes->contains(fn ($idx): bool => str_contains((string) $idx->indexdef, 'USING btree (product_id)')),
            'Expected B-tree index on sale_items(product_id).'
        );
    }

    private function createCompletedSale(
        User $user,
        CashShift $shift,
        Product $product,
        int $qty,
        string $method,
        string $invoice,
        Carbon $transactionDate,
        Carbon $paidAt
    ): Sale {
        $total = round((float) $product->selling_price * $qty, 2);

        $sale = Sale::create([
            'invoice_number' => $invoice,
            'user_id' => $user->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => $transactionDate,
            'total_amount' => $total,
            'status' => 'completed',
        ]);

        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'price' => $product->selling_price,
            'quantity' => $qty,
            'subtotal' => $total,
        ]);

        Payment::create([
            'sale_id' => $sale->id,
            'method' => $method,
            'amount_paid' => $total,
            'change_amount' => 0,
            'payment_status' => 'paid',
            'paid_at' => $paidAt,
        ]);

        return $sale;
    }

    private function createPendingSale(
        User $user,
        CashShift $shift,
        Product $product,
        int $qty,
        string $method,
        string $invoice,
        Carbon $transactionDate
    ): Sale {
        $total = round((float) $product->selling_price * $qty, 2);

        $sale = Sale::create([
            'invoice_number' => $invoice,
            'user_id' => $user->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => $transactionDate,
            'total_amount' => $total,
            'status' => 'pending',
        ]);

        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'price' => $product->selling_price,
            'quantity' => $qty,
            'subtotal' => $total,
        ]);

        Payment::create([
            'sale_id' => $sale->id,
            'method' => $method,
            'amount_paid' => 0,
            'change_amount' => 0,
            'payment_status' => 'pending',
            'paid_at' => null,
        ]);

        return $sale;
    }
}
