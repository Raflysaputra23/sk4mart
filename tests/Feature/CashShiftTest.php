<?php

namespace Tests\Feature;

use App\Models\CashShift;
use App\Models\Category;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ShiftService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CashShiftTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_open_shift_and_cannot_open_second_concurrent_shift(): void
    {
        $kasir = User::factory()->create([
            'name' => 'Siti Kasir',
            'role' => 'kasir',
        ]);
        $admin = User::factory()->admin()->create([
            'name' => 'Budi Admin',
        ]);

        // Tamu tidak bisa mengakses route shift
        $this->get('/shifts')->assertRedirect('/login');
        $this->post('/shifts/open', ['opening_cash' => 100000])->assertRedirect('/login');

        // Halaman awal tampilkan form buka shift tanpa em-dash
        $initialPage = $this->actingAs($kasir)->get('/shifts');
        $initialPage->assertOk()
            ->assertSee('Shift Kasir')
            ->assertSee('Buka Shift')
            ->assertSee('Modal Awal Kas');
        $this->assertStringNotContainsString("\u{2014}", $initialPage->getContent());

        // Tolak modal awal negatif atau di luar batas
        $this->actingAs($kasir)
            ->from('/shifts')
            ->post('/shifts/open', ['opening_cash' => -5000])
            ->assertRedirect('/shifts')
            ->assertSessionHasErrors('opening_cash');

        $this->actingAs($kasir)
            ->from('/shifts')
            ->post('/shifts/open', ['opening_cash' => 10000000000])
            ->assertRedirect('/shifts')
            ->assertSessionHasErrors('opening_cash');

        $this->assertSame(0, CashShift::count());

        // Modal awal Rp 0 diperbolehkan
        $openResponse = $this->actingAs($kasir)
            ->from('/shifts')
            ->post('/shifts/open', [
                'opening_cash' => 0,
                'notes' => 'Shift pagi laci kosong',
            ]);

        $openResponse->assertRedirect('/shifts')
            ->assertSessionHas('success');

        $shift = CashShift::query()->where('user_id', $kasir->id)->firstOrFail();
        $this->assertSame('open', $shift->status);
        $this->assertEquals(0.0, (float) $shift->opening_cash);
        $this->assertSame('Shift pagi laci kosong', $shift->notes);
        $this->assertNotNull($shift->opened_at);
        $this->assertNull($shift->closed_at);
        $this->assertSame($shift->id, app(ShiftService::class)->getActiveShift($kasir)?->id);

        // Indeks unik parsial blokir duplikat shift terbuka per pengguna
        try {
            DB::transaction(function () use ($kasir): void {
                CashShift::create([
                    'user_id' => $kasir->id,
                    'opening_cash' => 10000,
                    'opened_at' => now(),
                    'status' => 'open',
                ]);
            });
            $this->fail('Expected QueryException from PostgreSQL partial unique index cash_shifts_one_open_per_user.');
        } catch (QueryException $exception) {
            $this->assertSame('23505', (string) ($exception->errorInfo[0] ?? $exception->getCode()));
        }

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $kasir->id,
            'activity' => 'shift_opened',
        ]);

        // Lencana shift aktif tampil di shell aplikasi
        $activePage = $this->actingAs($kasir)->get('/shifts');
        $activePage->assertOk()
            ->assertSee('Shift Aktif')
            ->assertSee('Kas Seharusnya di Laci');
        $this->assertStringNotContainsString("\u{2014}", $activePage->getContent());

        // Buka shift kedua untuk pengguna sama ditolak lewat HTTP dan service
        $this->actingAs($kasir)
            ->from('/shifts')
            ->post('/shifts/open', ['opening_cash' => 100000])
            ->assertRedirect('/shifts')
            ->assertSessionHasErrors('opening_cash');

        try {
            app(ShiftService::class)->open($kasir, 100000, 'Percobaan kedua');
            $this->fail('Expected ValidationException when opening a second concurrent shift.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('opening_cash', $exception->errors());
        }

        $this->assertSame(1, CashShift::query()->where('user_id', $kasir->id)->where('status', 'open')->count());

        // Pengguna lain tetap bisa membuka shift secara bersamaan
        $adminShift = app(ShiftService::class)->open($admin, 200000, 'Shift admin');
        $this->assertTrue($adminShift->isOpen());
        $this->assertSame(2, CashShift::query()->where('status', 'open')->count());
    }

    public function test_closing_shift_is_hard_blocked_when_pending_sales_exist(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir']);
        $shift = app(ShiftService::class)->open($kasir, 100000);

        $completedCashSale = Sale::create([
            'invoice_number' => 'INV-20261119-0001',
            'user_id' => $kasir->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => now(),
            'total_amount' => 20000,
            'status' => 'completed',
        ]);
        Payment::create([
            'sale_id' => $completedCashSale->id,
            'method' => 'cash',
            'amount_paid' => 20000,
            'change_amount' => 0,
            'payment_status' => 'paid',
            'paid_at' => now(),
        ]);

        $pendingSale = Sale::create([
            'invoice_number' => 'INV-20261119-0002',
            'user_id' => $kasir->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => now(),
            'total_amount' => 35000,
            'status' => 'pending',
        ]);
        Payment::create([
            'sale_id' => $pendingSale->id,
            'method' => 'qris',
            'amount_paid' => 0,
            'change_amount' => 0,
            'payment_status' => 'pending',
        ]);

        // Halaman tampilkan peringatan pending, nomor faktur, dan tombol modal batal masal
        $page = $this->actingAs($kasir)->get('/shifts');
        $page->assertOk()
            ->assertSee('INV-20261119-0002')
            ->assertSee('Batalkan Semua Transaksi Pending &amp; Tutup Shift', false)
            ->assertSee('role="dialog"', false)
            ->assertSee('keydown.escape', false);

        // Tutup shift lewat HTTP tanpa cancel_pending diblokir
        $this->actingAs($kasir)
            ->from('/shifts')
            ->post(route('shifts.close', $shift), [
                'closing_cash' => 120000,
                'notes' => 'Coba tutup dengan pending',
            ])
            ->assertRedirect('/shifts')
            ->assertSessionHasErrors('pending_sales');

        // Tutup shift lewat service dengan cancelPending false diblokir
        try {
            app(ShiftService::class)->close($shift, 120000, 'Coba tutup', false, $kasir);
            $this->fail('Expected ValidationException when closing shift with pending sales.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('pending_sales', $exception->errors());
        }

        $shift->refresh();
        $pendingSale->refresh();
        $this->assertSame('open', $shift->status);
        $this->assertNull($shift->closed_at);
        $this->assertNull($shift->closing_cash);
        $this->assertNull($shift->expected_cash);
        $this->assertSame('pending', $pendingSale->status);
        $this->assertSame('pending', $pendingSale->payment->payment_status);
    }

    public function test_cancel_all_pending_and_close_shift_cancels_pending_sales_without_touching_stock_and_calculates_expected_cash(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir']);
        $category = Category::create(['name' => 'Minuman']);
        $product = Product::create([
            'category_id' => $category->id,
            'code' => 'MNM-777',
            'name' => 'Teh Botol Dingin',
            'purchase_price' => 3000,
            'selling_price' => 5000,
            'stock' => 20,
            'min_stock' => 5,
            'unit' => 'botol',
            'is_active' => true,
        ]);

        $shift = app(ShiftService::class)->open($kasir, 150000, 'Modal pagi');

        // Perkiraan kas menambah total transaksi tunai bukan nominal uang diterima.
        $cashSale = Sale::create([
            'invoice_number' => 'INV-20261119-1001',
            'user_id' => $kasir->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => now(),
            'total_amount' => 25000,
            'status' => 'completed',
        ]);
        Payment::create([
            'sale_id' => $cashSale->id,
            'method' => 'cash',
            'amount_paid' => 50000,
            'change_amount' => 25000,
            'payment_status' => 'paid',
            'paid_at' => now(),
        ]);

        // Transaksi QRIS lunas tidak masuk perkiraan kas tunai laci
        $qrisSale = Sale::create([
            'invoice_number' => 'INV-20261119-1002',
            'user_id' => $kasir->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => now(),
            'total_amount' => 40000,
            'status' => 'completed',
        ]);
        Payment::create([
            'sale_id' => $qrisSale->id,
            'method' => 'qris',
            'amount_paid' => 40000,
            'change_amount' => 0,
            'payment_status' => 'paid',
            'paid_at' => now(),
        ]);

        // Transaksi tunai batal tidak masuk perkiraan kas tunai
        $cancelledSale = Sale::create([
            'invoice_number' => 'INV-20261119-1003',
            'user_id' => $kasir->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => now(),
            'total_amount' => 10000,
            'status' => 'cancelled',
            'cancelled_by' => $kasir->id,
            'cancelled_at' => now(),
            'cancellation_reason' => 'Dibatalkan sebelumnya',
        ]);
        Payment::create([
            'sale_id' => $cancelledSale->id,
            'method' => 'cash',
            'amount_paid' => 10000,
            'change_amount' => 0,
            'payment_status' => 'refunded',
            'paid_at' => now(),
        ]);

        // Dua transaksi pending yang memakai produk terkait
        $pendingOne = Sale::create([
            'invoice_number' => 'INV-20261119-1004',
            'user_id' => $kasir->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => now(),
            'total_amount' => 15000,
            'status' => 'pending',
        ]);
        SaleItem::create([
            'sale_id' => $pendingOne->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'price' => 5000,
            'quantity' => 3,
            'subtotal' => 15000,
        ]);
        Payment::create([
            'sale_id' => $pendingOne->id,
            'method' => 'cash',
            'amount_paid' => 0,
            'change_amount' => 0,
            'payment_status' => 'pending',
        ]);

        $pendingTwo = Sale::create([
            'invoice_number' => 'INV-20261119-1005',
            'user_id' => $kasir->id,
            'cash_shift_id' => $shift->id,
            'transaction_date' => now(),
            'total_amount' => 10000,
            'status' => 'pending',
        ]);
        SaleItem::create([
            'sale_id' => $pendingTwo->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'price' => 5000,
            'quantity' => 2,
            'subtotal' => 10000,
        ]);
        Payment::create([
            'sale_id' => $pendingTwo->id,
            'method' => 'qris',
            'amount_paid' => 0,
            'change_amount' => 0,
            'payment_status' => 'pending',
        ]);

        // Cek hasil ringkasan ShiftService
        $summary = app(ShiftService::class)->summarize($shift);
        $this->assertEquals(150000.0, $summary['opening_cash']);
        $this->assertEquals(25000.0, $summary['cash_sales_total']);
        $this->assertEquals(40000.0, $summary['qris_sales_total']);
        $this->assertEquals(175000.0, $summary['expected_cash']);
        $this->assertSame(2, $summary['pending_count']);
        $this->assertCount(2, $summary['pending_sales']);
        $this->assertTrue($summary['pending_sales']->first()->relationLoaded('payment'));
        $this->assertTrue($summary['pending_sales']->first()->relationLoaded('user'));

        // Batalkan semua pending dan tutup shift dengan kas fisik 170000
        $response = $this->actingAs($kasir)
            ->from('/shifts')
            ->post(route('shifts.close', $shift), [
                'closing_cash' => 170000,
                'notes' => 'Kurang Rp 5.000 di laci',
                'cancel_pending' => 1,
            ]);

        $response->assertRedirect('/shifts')
            ->assertSessionHas('success');

        $shift->refresh();
        $this->assertSame('closed', $shift->status);
        $this->assertNull(app(ShiftService::class)->getActiveShift($kasir));
        $this->assertNotNull($shift->closed_at);
        $this->assertEquals(170000.0, (float) $shift->closing_cash);
        $this->assertEquals(175000.0, (float) $shift->expected_cash);
        $this->assertEquals(-5000.0, (float) $shift->difference);
        $this->assertStringContainsString('Modal pagi', (string) $shift->notes);
        $this->assertStringContainsString('Kurang Rp 5.000 di laci', (string) $shift->notes);

        // Semua transaksi pending dibatalkan dan pembayaran ditandai gagal
        foreach ([$pendingOne->fresh('payment'), $pendingTwo->fresh('payment')] as $cancelledPending) {
            $this->assertSame('cancelled', $cancelledPending->status);
            $this->assertSame($kasir->id, $cancelledPending->cancelled_by);
            $this->assertNotNull($cancelledPending->cancelled_at);
            $this->assertSame('Dibatalkan saat penutupan shift', $cancelledPending->cancellation_reason);
            $this->assertSame('failed', $cancelledPending->payment->payment_status);
        }

        // Transaksi selesai tetap berstatus completed dan paid
        $this->assertSame('completed', $cashSale->fresh()->status);
        $this->assertSame('paid', $cashSale->payment->fresh()->payment_status);

        // Stok dan mutasi stok tidak berubah sama sekali
        $this->assertSame(20, $product->fresh()->stock);
        $this->assertSame(0, StockMovement::count());

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $kasir->id,
            'activity' => 'shift_closed',
        ]);
        $this->assertSame(
            2,
            DB::table('activity_logs')->where('user_id', $kasir->id)->where('activity', 'sale_cancelled')->count()
        );

        // Menutup shift yang sudah tertutup ditolak
        $this->actingAs($kasir)
            ->from('/shifts')
            ->post(route('shifts.close', $shift), [
                'closing_cash' => 170000,
                'cancel_pending' => 1,
            ])
            ->assertRedirect('/shifts')
            ->assertSessionHasErrors('shift');

        // Pengguna bisa membuka shift baru setelah penutupan bersih
        $nextShift = app(ShiftService::class)->open($kasir, 50000);
        $this->assertTrue($nextShift->isOpen());
    }

    public function test_kasir_can_only_view_and_close_own_shifts_while_admin_sees_all(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Admin Toko']);
        $kasirA = User::factory()->create(['name' => 'Kasir Alpha', 'role' => 'kasir']);
        $kasirB = User::factory()->create(['name' => 'Kasir Beta', 'role' => 'kasir']);

        $shiftA = app(ShiftService::class)->open($kasirA, 100000, 'Catatan Rahasia Alpha');
        $shiftB = app(ShiftService::class)->open($kasirB, 250000, 'Catatan Rahasia Beta');

        // Kasir A hanya melihat shift miliknya bukan milik Kasir B
        $kasirAPage = $this->actingAs($kasirA)->get('/shifts');
        $kasirAPage->assertOk()
            ->assertSee('Catatan Rahasia Alpha')
            ->assertDontSee('Kasir Beta')
            ->assertDontSee('Catatan Rahasia Beta');

        // Kasir A bisa lihat detail shift sendiri namun ditolak 403 untuk Kasir B
        $this->actingAs($kasirA)->get(route('shifts.show', $shiftA))->assertOk();
        $this->actingAs($kasirA)->get(route('shifts.show', $shiftB))->assertForbidden();

        // Kasir A ditolak 403 saat mencoba menutup shift Kasir B
        $this->actingAs($kasirA)->post(route('shifts.close', $shiftB), [])->assertForbidden();
        $this->actingAs($kasirA)->post(route('shifts.close', $shiftB), ['closing_cash' => 250000])->assertForbidden();
        $this->assertSame('open', $shiftB->fresh()->status);

        // Admin melihat semua shift dan bisa memfilter user_id maupun status
        $adminPage = $this->actingAs($admin)->get('/shifts');
        $adminPage->assertOk()
            ->assertSee('Kasir Alpha')
            ->assertSee('Kasir Beta');

        $filteredAdminPage = $this->actingAs($admin)->get('/shifts?user_id='.$kasirB->id.'&status=open');
        $filteredAdminPage->assertOk()
            ->assertSee('Kasir Beta')
            ->assertDontSee('Catatan Rahasia Alpha');

        // Parameter query tidak valid tidak memicu error 500
        $this->actingAs($admin)->get('/shifts?status[]=invalid&user_id[]=invalid')->assertOk();

        // Admin bisa melihat dan menutup shift milik Kasir B
        $this->actingAs($admin)->get(route('shifts.show', $shiftB))
            ->assertOk()
            ->assertSee('Kasir Beta');

        $this->actingAs($admin)
            ->from(route('shifts.show', $shiftB))
            ->post(route('shifts.close', $shiftB), [
                'closing_cash' => 260000,
                'notes' => 'Ditutup oleh Admin',
            ])
            ->assertRedirect('/shifts')
            ->assertSessionHas('success');

        $shiftB->refresh();
        $this->assertSame('closed', $shiftB->status);
        $this->assertEquals(260000.0, (float) $shiftB->closing_cash);
        $this->assertEquals(250000.0, (float) $shiftB->expected_cash);
        $this->assertEquals(10000.0, (float) $shiftB->difference);
    }

    public function test_shifts_index_has_bounded_queries_responsive_markup_and_zero_em_dashes(): void
    {
        $admin = User::factory()->admin()->create();
        $kasir = User::factory()->create(['role' => 'kasir']);

        $openShift = app(ShiftService::class)->open($admin, 120000);

        for ($i = 1; $i <= 5; $i++) {
            $sale = Sale::create([
                'invoice_number' => "INV-20261119-800{$i}",
                'user_id' => $admin->id,
                'cash_shift_id' => $openShift->id,
                'transaction_date' => now(),
                'total_amount' => 10000 * $i,
                'status' => 'pending',
            ]);
            Payment::create([
                'sale_id' => $sale->id,
                'method' => $i % 2 === 0 ? 'qris' : 'cash',
                'amount_paid' => 0,
                'change_amount' => 0,
                'payment_status' => 'pending',
            ]);
        }

        for ($i = 1; $i <= 18; $i++) {
            $closedShift = app(ShiftService::class)->open($kasir, 100000 + ($i * 1000));
            app(ShiftService::class)->close($closedShift, 100000 + ($i * 1000), null, false, $kasir);
        }

        $this->actingAs($admin);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->get('/shifts');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('min-w-0', $html);
        $this->assertStringContainsString('flex-wrap', $html);
        $this->assertStringContainsString('min-h-[44px]', $html);
        $this->assertStringNotContainsString("\u{2014}", $html);

        $this->assertLessThanOrEqual(
            14,
            count($queries),
            'Expected bounded query count on /shifts without N+1 queries, got '.count($queries)
        );
    }

    public function test_shift_detail_displays_transaction_totals_and_scoped_transaction_history(): void
    {
        $admin = User::factory()->admin()->create();
        $kasirA = User::factory()->create(['role' => 'kasir', 'name' => 'Kasir Satu']);
        $kasirB = User::factory()->create(['role' => 'kasir', 'name' => 'Kasir Dua']);

        $shiftA = app(ShiftService::class)->open($kasirA, 100000);
        $shiftB = app(ShiftService::class)->open($kasirB, 50000);

        $saleCash = Sale::create([
            'invoice_number' => 'INV-20261126-1001',
            'user_id' => $kasirA->id,
            'cash_shift_id' => $shiftA->id,
            'transaction_date' => now()->subMinutes(15),
            'total_amount' => 30000,
            'status' => 'completed',
        ]);
        Payment::create([
            'sale_id' => $saleCash->id,
            'method' => 'cash',
            'amount_paid' => 50000,
            'change_amount' => 20000,
            'payment_status' => 'paid',
            'paid_at' => now()->subMinutes(14),
        ]);

        $saleQris = Sale::create([
            'invoice_number' => 'INV-20261126-1002',
            'user_id' => $kasirA->id,
            'cash_shift_id' => $shiftA->id,
            'transaction_date' => now()->subMinutes(10),
            'total_amount' => 45000,
            'status' => 'completed',
        ]);
        Payment::create([
            'sale_id' => $saleQris->id,
            'method' => 'qris',
            'amount_paid' => 45000,
            'change_amount' => 0,
            'payment_status' => 'paid',
            'paid_at' => now()->subMinutes(9),
        ]);

        $saleCancelled = Sale::create([
            'invoice_number' => 'INV-20261126-1003',
            'user_id' => $kasirA->id,
            'cash_shift_id' => $shiftA->id,
            'transaction_date' => now()->subMinutes(5),
            'total_amount' => 15000,
            'status' => 'cancelled',
            'cancelled_by' => $kasirA->id,
            'cancelled_at' => now()->subMinutes(4),
            'cancellation_reason' => 'Pembeli batal',
        ]);
        Payment::create([
            'sale_id' => $saleCancelled->id,
            'method' => 'cash',
            'amount_paid' => 0,
            'change_amount' => 0,
            'payment_status' => 'failed',
        ]);

        $salePending = Sale::create([
            'invoice_number' => 'INV-20261126-1004',
            'user_id' => $kasirA->id,
            'cash_shift_id' => $shiftA->id,
            'transaction_date' => now()->subMinutes(2),
            'total_amount' => 20000,
            'status' => 'pending',
        ]);
        Payment::create([
            'sale_id' => $salePending->id,
            'method' => 'qris',
            'amount_paid' => 0,
            'change_amount' => 0,
            'payment_status' => 'pending',
        ]);

        $otherShiftSale = Sale::create([
            'invoice_number' => 'INV-20261126-9999',
            'user_id' => $kasirB->id,
            'cash_shift_id' => $shiftB->id,
            'transaction_date' => now(),
            'total_amount' => 99000,
            'status' => 'completed',
        ]);
        Payment::create([
            'sale_id' => $otherShiftSale->id,
            'method' => 'cash',
            'amount_paid' => 100000,
            'change_amount' => 1000,
            'payment_status' => 'paid',
            'paid_at' => now(),
        ]);

        // Ringkasan service tetap hitung kas yang sama ditambah rincian jumlah transaksi
        $summaryA = app(ShiftService::class)->summarize($shiftA);
        $this->assertEquals(100000.0, $summaryA['opening_cash']);
        $this->assertEquals(30000.0, $summaryA['cash_sales_total']);
        $this->assertEquals(45000.0, $summaryA['qris_sales_total']);
        $this->assertEquals(130000.0, $summaryA['expected_cash']);
        $this->assertSame(4, $summaryA['total_transactions_count']);
        $this->assertSame(2, $summaryA['completed_count']);
        $this->assertEquals(75000.0, $summaryA['completed_total']);
        $this->assertSame(1, $summaryA['cancelled_count']);
        $this->assertEquals(15000.0, $summaryA['cancelled_total']);
        $this->assertSame(1, $summaryA['pending_count']);

        // Halaman /shifts tampilkan ringkasan jumlah transaksi tanpa tabel riwayat transaksi shift (Opsi 2)
        $indexHtml = $this->actingAs($kasirA)->get('/shifts')->assertOk()->getContent();
        $this->assertStringContainsString('4 transaksi', $indexHtml);
        $this->assertStringContainsString('2 transaksi', $indexHtml);
        $this->assertStringContainsString('1 transaksi', $indexHtml);
        $this->assertStringNotContainsString("Riwayat Transaksi Shift #{$shiftA->id}", $indexHtml);

        // Halaman detail shift tampilkan tabel riwayat transaksi khusus shift tersebut
        $detailPage = $this->actingAs($kasirA)->get(route('shifts.show', $shiftA))->assertOk();
        $detailHtml = $detailPage->getContent();
        $this->assertStringContainsString("Riwayat Transaksi Shift #{$shiftA->id}", $detailHtml);
        $this->assertStringContainsString('INV-20261126-1001', $detailHtml);
        $this->assertStringContainsString('INV-20261126-1002', $detailHtml);
        $this->assertStringContainsString('INV-20261126-1003', $detailHtml);
        $this->assertStringContainsString('INV-20261126-1004', $detailHtml);
        $this->assertStringContainsString(route('transactions.show', $saleCash), $detailHtml);
        $this->assertStringNotContainsString('INV-20261126-9999', $detailHtml);
        $this->assertStringNotContainsString("\u{2014}", $detailHtml);

        // Filter riwayat transaksi di halaman detail shift berjalan akurat
        $cancelledFilterHtml = $this->actingAs($kasirA)
            ->get(route('shifts.show', ['cashShift' => $shiftA, 'tx_status' => 'cancelled']))
            ->assertOk()
            ->getContent();
        $cancelledTxSection = Str::between($cancelledFilterHtml, "Riwayat Transaksi Shift #{$shiftA->id}", 'Riwayat Shift Kasir');
        $this->assertStringContainsString('INV-20261126-1003', $cancelledTxSection);
        $this->assertStringNotContainsString('INV-20261126-1001', $cancelledTxSection);
        $this->assertStringNotContainsString('INV-20261126-1002', $cancelledTxSection);
        $this->assertStringNotContainsString('INV-20261126-1004', $cancelledTxSection);

        $qrisSearchHtml = $this->actingAs($admin)
            ->get(route('shifts.show', ['cashShift' => $shiftA, 'tx_method' => 'qris', 'tx_search' => '1002']))
            ->assertOk()
            ->getContent();
        $qrisTxSection = Str::between($qrisSearchHtml, "Riwayat Transaksi Shift #{$shiftA->id}", 'Riwayat Shift Kasir');
        $this->assertStringContainsString('INV-20261126-1002', $qrisTxSection);
        $this->assertStringNotContainsString('INV-20261126-1001', $qrisTxSection);
        $this->assertStringNotContainsString('INV-20261126-1003', $qrisTxSection);
        $this->assertStringNotContainsString('INV-20261126-1004', $qrisTxSection);

        // Parameter filter transaksi berbentuk array tidak memicu error 500
        $this->actingAs($admin)
            ->get(route('shifts.show', $shiftA).'?tx_status[]=bad&tx_method[]=bad&tx_search[]=bad')
            ->assertOk();

        // Kasir A tetap ditolak 403 saat membuka detail shift Kasir B
        $this->actingAs($kasirA)->get(route('shifts.show', $shiftB))->assertForbidden();
    }
}
