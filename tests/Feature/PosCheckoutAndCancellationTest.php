<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StoreSetting;
use App\Models\User;
use App\Services\SaleService;
use App\Services\ShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PosCheckoutAndCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_creates_pending_sale_without_reducing_stock(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir', 'name' => 'Siti Kasir']);
        $category = Category::create(['name' => 'Makanan']);

        $roti = Product::create([
            'category_id' => $category->id,
            'code' => 'MKN-001',
            'name' => 'Roti Bakar Keju',
            'purchase_price' => 5000,
            'selling_price' => 8000,
            'stock' => 15,
            'min_stock' => 3,
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        $air = Product::create([
            'category_id' => $category->id,
            'code' => 'MNM-001',
            'name' => 'Air Mineral 600ml',
            'purchase_price' => 2000,
            'selling_price' => 3500,
            'stock' => 24,
            'min_stock' => 5,
            'unit' => 'botol',
            'is_active' => true,
        ]);
        $inactive = Product::create([
            'category_id' => $category->id,
            'code' => 'OFF-001',
            'name' => 'Produk Nonaktif',
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'stock' => 10,
            'min_stock' => 2,
            'unit' => 'pcs',
            'is_active' => false,
        ]);

        // Tanpa shift aktif, halaman POS tampilkan gerbang shift dan tolak checkout
        $noShiftPos = $this->actingAs($kasir)->get('/pos');
        $noShiftPos->assertOk()
            ->assertSee('Buka Shift Kasir');
        $this->assertStringNotContainsString("\u{2014}", $noShiftPos->getContent());

        $this->actingAs($kasir)->postJson('/pos/checkout', [
            'method' => 'cash',
            'items' => [
                ['product_id' => $roti->id, 'quantity' => 1],
            ],
        ])->assertStatus(422);

        // Buka shift dari modal POS kembali mengarah ke /pos
        $this->actingAs($kasir)
            ->from('/pos')
            ->post(route('shifts.open'), [
                'opening_cash' => 100000,
                'redirect_to' => 'pos',
            ])
            ->assertRedirect('/pos')
            ->assertSessionHas('success');

        $shift = app(ShiftService::class)->getActiveShift($kasir);
        $this->assertNotNull($shift);

        // Endpoint produk POS hanya mengirim produk aktif
        $productsJson = $this->actingAs($kasir)->getJson('/pos/products');
        $productsJson->assertOk()
            ->assertJsonFragment(['code' => 'MKN-001'])
            ->assertJsonMissing(['code' => 'OFF-001']);

        // Checkout dengan product_id ganda menggabungkan jumlah dan abaikan harga dari klien
        $response = $this->actingAs($kasir)->postJson('/pos/checkout', [
            'method' => 'cash',
            'total_amount' => 100, // Field total dari klien harus diabaikan
            'items' => [
                ['product_id' => $roti->id, 'quantity' => 2, 'price' => 1],
                ['product_id' => $roti->id, 'quantity' => 1, 'price' => 1],
                ['product_id' => $air->id, 'quantity' => 2],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('sale.status', 'pending')
            ->assertJsonPath('sale.payment.payment_status', 'pending')
            ->assertJsonPath('sale.payment.method', 'cash');

        $sale = Sale::with(['items', 'payment'])->firstOrFail();
        $todayPrefix = 'INV-'.now()->format('Ymd').'-';

        $this->assertStringStartsWith($todayPrefix, $sale->invoice_number);
        $this->assertMatchesRegularExpression('/^INV-\d{8}-\d{4,}$/', $sale->invoice_number);
        $this->assertSame($kasir->id, $sale->user_id);
        $this->assertSame($shift->id, $sale->cash_shift_id);
        $this->assertSame('pending', $sale->status);
        // 3 * 8000 + 2 * 3500 = 31000
        $this->assertEquals(31000.0, (float) $sale->total_amount);
        $this->assertCount(2, $sale->items);

        $rotiLine = $sale->items->firstWhere('product_id', $roti->id);
        $this->assertNotNull($rotiLine);
        $this->assertSame('Roti Bakar Keju', $rotiLine->product_name);
        $this->assertSame(3, $rotiLine->quantity);
        $this->assertEquals(8000.0, (float) $rotiLine->price);
        $this->assertEquals(24000.0, (float) $rotiLine->subtotal);

        $this->assertSame('cash', $sale->payment->method);
        $this->assertSame('pending', $sale->payment->payment_status);
        $this->assertEquals(0.0, (float) $sale->payment->amount_paid);
        $this->assertEquals(0.0, (float) $sale->payment->change_amount);

        // Produk nonaktif ditolak saat checkout
        $this->actingAs($kasir)->postJson('/pos/checkout', [
            'method' => 'cash',
            'items' => [
                ['product_id' => $inactive->id, 'quantity' => 1],
            ],
        ])->assertStatus(422);

        // Tahap 1 tidak boleh mengurangi stok atau membuat mutasi stok
        $this->assertSame(15, $roti->fresh()->stock);
        $this->assertSame(24, $air->fresh()->stock);
        $this->assertSame(0, StockMovement::count());

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $kasir->id,
            'activity' => 'sale_pending_created',
        ]);

        // Checkout kedua menaikkan nomor urut faktur dengan benar
        $secondResponse = $this->actingAs($kasir)->postJson('/pos/checkout', [
            'method' => 'qris',
            'items' => [
                ['product_id' => $air->id, 'quantity' => 1],
            ],
        ]);
        $secondResponse->assertCreated();
        $secondInvoice = $secondResponse->json('sale.invoice_number');
        $this->assertNotSame($sale->invoice_number, $secondInvoice);
        $this->assertStringStartsWith($todayPrefix, $secondInvoice);

        // Endpoint antrean mengembalikan daftar transaksi pending
        $this->actingAs($kasir)->getJson('/pos/pending')
            ->assertOk()
            ->assertJsonFragment(['invoice_number' => $sale->invoice_number])
            ->assertJsonFragment(['invoice_number' => $secondInvoice]);

        // Transaksi pending bisa dibatalkan kasir dengan alasan wajib tanpa ubah stok
        $this->actingAs($kasir)->postJson("/pos/sales/{$secondResponse->json('sale.id')}/cancel-pending", [
            'reason' => '   ',
        ])->assertStatus(422);

        $this->actingAs($kasir)->postJson("/pos/sales/{$secondResponse->json('sale.id')}/cancel-pending", [
            'reason' => 'Pembeli batal membeli',
        ])->assertOk()
            ->assertJsonPath('sale.status', 'cancelled')
            ->assertJsonPath('sale.payment.payment_status', 'failed');

        $this->assertSame(24, $air->fresh()->stock);
        $this->assertSame(0, StockMovement::count());
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $kasir->id,
            'activity' => 'sale_pending_cancelled',
        ]);
    }

    public function test_cash_payment_rejects_insufficient_cash_and_completes_with_change_when_sufficient(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir']);
        $category = Category::create(['name' => 'Alat Tulis']);
        $pena = Product::create([
            'category_id' => $category->id,
            'code' => 'ATK-010',
            'name' => 'Pulpen Hitam',
            'purchase_price' => 1500,
            'selling_price' => 3000,
            'stock' => 20,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $shift = app(ShiftService::class)->open($kasir, 50000);
        $sale = app(SaleService::class)->createPendingCheckout($kasir, $shift, [
            ['product_id' => $pena->id, 'quantity' => 4], // total 12000
        ], 'cash');

        // Nominal uang tunai kurang dari tagihan ditolak
        $this->actingAs($kasir)->postJson("/pos/sales/{$sale->id}/confirm-payment", [
            'method' => 'cash',
            'amount_paid' => 10000,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('amount_paid');

        $this->assertSame('pending', $sale->fresh()->status);
        $this->assertSame(20, $pena->fresh()->stock);
        $this->assertSame(0, StockMovement::count());

        // Nominal tunai cukup berhasil beserta kembaliannya
        $confirmResponse = $this->actingAs($kasir)->postJson("/pos/sales/{$sale->id}/confirm-payment", [
            'method' => 'cash',
            'amount_paid' => 20000,
        ]);

        $confirmResponse->assertOk()
            ->assertJsonPath('sale.status', 'completed')
            ->assertJsonPath('sale.payment.payment_status', 'paid')
            ->assertJsonPath('sale.payment.method', 'cash')
            ->assertJsonPath('receipt_url', route('transactions.show', $sale))
            ->assertJsonStructure([
                'sale' => ['id', 'invoice_number', 'total_amount', 'status', 'items', 'payment', 'user'],
                'receipt_url',
                'auto_print_receipt',
                'receipt_paper_size',
            ]);

        $sale->refresh();
        $payment = $sale->payment->fresh();

        $this->assertSame('completed', $sale->status);
        $this->assertSame('paid', $payment->payment_status);
        $this->assertSame('cash', $payment->method);
        $this->assertEquals(20000.0, (float) $payment->amount_paid);
        $this->assertEquals(8000.0, (float) $payment->change_amount);
        $this->assertNotNull($payment->paid_at);

        $this->assertSame(16, $pena->fresh()->stock);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $pena->id,
            'type' => 'sale',
            'quantity' => 4,
            'stock_before' => 20,
            'stock_after' => 16,
            'reference_type' => 'sale',
            'reference_id' => $sale->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $kasir->id,
            'activity' => 'sale_completed',
        ]);
    }

    public function test_qris_confirmation_deducts_stock_atomically_and_allows_admin_cross_user_confirmation(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Admin Utama']);
        $kasir = User::factory()->create(['role' => 'kasir', 'name' => 'Kasir Pagi']);
        $category = Category::create(['name' => 'Minuman']);
        $kopi = Product::create([
            'category_id' => $category->id,
            'code' => 'MNM-202',
            'name' => 'Kopi Susu Botol',
            'purchase_price' => 6000,
            'selling_price' => 12500,
            'stock' => 10,
            'min_stock' => 2,
            'unit' => 'botol',
            'is_active' => true,
        ]);

        StoreSetting::current();

        $kasirShift = app(ShiftService::class)->open($kasir, 100000);
        // Admin tanpa shift pribadi tetap bisa konfirmasi transaksi QRIS kasir dari halaman detail
        $this->assertNull(app(ShiftService::class)->getActiveShift($admin));

        $sale = app(SaleService::class)->createPendingCheckout($kasir, $kasirShift, [
            ['product_id' => $kopi->id, 'quantity' => 2], // total 25000
        ], 'qris');

        // Admin membuka halaman detail transaksi sebelum konfirmasi
        $this->actingAs($admin)->get(route('transactions.show', $sale))
            ->assertOk()
            ->assertSee($sale->invoice_number)
            ->assertSee('Konfirmasi');

        $response = $this->actingAs($admin)
            ->from(route('transactions.show', $sale))
            ->post(route('transactions.confirm-payment', $sale), [
                'method' => 'qris',
                'reference_number' => 'QRIS-RRN-998877',
            ]);

        $response->assertRedirect(route('transactions.show', $sale))
            ->assertSessionHas('success');

        $sale->refresh();
        $payment = $sale->payment->fresh();

        $this->assertSame('completed', $sale->status);
        $this->assertSame($kasirShift->id, $sale->cash_shift_id);
        $this->assertSame('qris', $payment->method);
        $this->assertSame('paid', $payment->payment_status);
        $this->assertEquals(25000.0, (float) $payment->amount_paid);
        $this->assertEquals(0.0, (float) $payment->change_amount);
        $this->assertSame('QRIS-RRN-998877', $payment->reference_number);
        $this->assertNotNull($payment->paid_at);

        $this->assertSame(8, $kopi->fresh()->stock);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $kopi->id,
            'user_id' => $admin->id,
            'type' => 'sale',
            'quantity' => 2,
            'stock_before' => 10,
            'stock_after' => 8,
            'reference_type' => 'sale',
            'reference_id' => $sale->id,
        ]);
    }

    public function test_checkout_or_confirmation_exceeding_stock_is_rejected(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir']);
        $category = Category::create(['name' => 'Snack']);
        $keripik = Product::create([
            'category_id' => $category->id,
            'code' => 'SNK-005',
            'name' => 'Keripik Singkong',
            'purchase_price' => 4000,
            'selling_price' => 7000,
            'stock' => 3,
            'min_stock' => 1,
            'unit' => 'bungkus',
            'is_active' => true,
        ]);

        $shift = app(ShiftService::class)->open($kasir, 50000);

        // Tahap 1 menolak checkout jika melebihi stok tersedia
        $this->actingAs($kasir)->postJson('/pos/checkout', [
            'method' => 'cash',
            'items' => [
                ['product_id' => $keripik->id, 'quantity' => 4],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors('items');

        $this->assertSame(0, Sale::count());

        // Tahap 2 juga menolak konfirmasi jika stok turun setelah pending checkout
        $sale = app(SaleService::class)->createPendingCheckout($kasir, $shift, [
            ['product_id' => $keripik->id, 'quantity' => 3],
        ], 'cash');

        $keripik->update(['stock' => 1]);

        $this->actingAs($kasir)->postJson("/pos/sales/{$sale->id}/confirm-payment", [
            'method' => 'cash',
            'amount_paid' => 25000,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('stock');

        $this->assertSame('pending', $sale->fresh()->status);
        $this->assertSame(1, $keripik->fresh()->stock);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_second_payment_confirmation_for_last_stock_is_rejected_and_stock_never_goes_negative(): void
    {
        // Uji balapan stok untuk unit terakhir
        $kasirA = User::factory()->create(['role' => 'kasir', 'name' => 'Kasir Satu']);
        $kasirB = User::factory()->create(['role' => 'kasir', 'name' => 'Kasir Dua']);
        $category = Category::create(['name' => 'Elektronik']);
        $flashdisk = Product::create([
            'category_id' => $category->id,
            'code' => 'ELK-001',
            'name' => 'Flashdisk 32GB',
            'purchase_price' => 45000,
            'selling_price' => 65000,
            'stock' => 1,
            'min_stock' => 2,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $shiftA = app(ShiftService::class)->open($kasirA, 100000);
        $shiftB = app(ShiftService::class)->open($kasirB, 100000);

        // Kedua kasir membuat transaksi pending untuk unit terakhir yang tersisa
        $saleA = app(SaleService::class)->createPendingCheckout($kasirA, $shiftA, [
            ['product_id' => $flashdisk->id, 'quantity' => 1],
        ], 'cash');
        $saleB = app(SaleService::class)->createPendingCheckout($kasirB, $shiftB, [
            ['product_id' => $flashdisk->id, 'quantity' => 1],
        ], 'qris');

        $this->assertSame(1, $flashdisk->fresh()->stock);

        // Konfirmasi pertama berhasil mengambil unit terakhir
        $this->actingAs($kasirA)->postJson("/pos/sales/{$saleA->id}/confirm-payment", [
            'method' => 'cash',
            'amount_paid' => 70000,
        ])->assertOk()
            ->assertJsonPath('sale.status', 'completed');

        $this->assertSame(0, $flashdisk->fresh()->stock);

        // Konfirmasi kedua untuk unit terakhir ditolak tanpa membuat stok minus
        $this->actingAs($kasirB)->postJson("/pos/sales/{$saleB->id}/confirm-payment", [
            'method' => 'qris',
            'reference_number' => 'QRIS-RACE-02',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('stock');

        $flashdisk->refresh();
        $saleB->refresh();

        $this->assertSame(0, $flashdisk->stock);
        $this->assertGreaterThanOrEqual(0, $flashdisk->stock);
        $this->assertSame('pending', $saleB->status);
        $this->assertSame('pending', $saleB->payment->payment_status);
        $this->assertSame(1, StockMovement::where('product_id', $flashdisk->id)->where('type', 'sale')->count());
    }

    public function test_pending_sale_retains_snapshot_price_and_name_when_product_is_updated_before_payment(): void
    {
        // Uji snapshot harga dan nama saat pending checkout
        $kasir = User::factory()->create(['role' => 'kasir']);
        $category = Category::create(['name' => 'Minuman']);
        $jus = Product::create([
            'category_id' => $category->id,
            'code' => 'MNM-301',
            'name' => 'Jus Jeruk Original',
            'purchase_price' => 4000,
            'selling_price' => 7500,
            'stock' => 10,
            'min_stock' => 2,
            'unit' => 'gelas',
            'is_active' => true,
        ]);

        $shift = app(ShiftService::class)->open($kasir, 50000);
        $pendingSale = app(SaleService::class)->createPendingCheckout($kasir, $shift, [
            ['product_id' => $jus->id, 'quantity' => 2], // total snapshot 15000
        ], 'cash');

        // Admin mengubah nama dan menaikkan harga jual saat transaksi masih pending
        $jus->update([
            'name' => 'Jus Jeruk Spesial Jumbo',
            'selling_price' => 12000,
        ]);

        $this->actingAs($kasir)->postJson("/pos/sales/{$pendingSale->id}/confirm-payment", [
            'method' => 'cash',
            'amount_paid' => 20000,
        ])->assertOk();

        $completedSale = $pendingSale->fresh(['items', 'payment']);
        $item = $completedSale->items->firstOrFail();

        $this->assertSame('completed', $completedSale->status);
        $this->assertEquals(15000.0, (float) $completedSale->total_amount);
        $this->assertSame('Jus Jeruk Original', $item->product_name);
        $this->assertEquals(7500.0, (float) $item->price);
        $this->assertEquals(15000.0, (float) $item->subtotal);
        $this->assertEquals(20000.0, (float) $completedSale->payment->amount_paid);
        $this->assertEquals(5000.0, (float) $completedSale->payment->change_amount);
    }

    public function test_cancelling_completed_cash_sale_from_closed_shift_restores_stock_once_without_mutating_closed_shift(): void
    {
        // Uji batas pembatalan ganda dan shift tertutup
        $admin = User::factory()->admin()->create(['name' => 'Admin Koreksi']);
        $kasir = User::factory()->create(['role' => 'kasir', 'name' => 'Kasir Shift']);
        $category = Category::create(['name' => 'Alat Tulis']);
        $buku = Product::create([
            'category_id' => $category->id,
            'code' => 'ATK-500',
            'name' => 'Buku Tulis 58 Lembar',
            'purchase_price' => 3000,
            'selling_price' => 5000,
            'stock' => 12,
            'min_stock' => 3,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $shift = app(ShiftService::class)->open($kasir, 100000, 'Shift pagi');
        $sale = app(SaleService::class)->createPendingCheckout($kasir, $shift, [
            ['product_id' => $buku->id, 'quantity' => 3], // 15000
        ], 'cash');
        $sale = app(SaleService::class)->confirmPayment($sale, 'cash', 20000, null, $kasir);

        $this->assertSame(9, $buku->fresh()->stock);

        // Tutup shift bersih dengan selisih nol
        $closedShift = app(ShiftService::class)->close($shift, 115000, 'Tutup sore', false, $kasir);
        $this->assertSame('closed', $closedShift->status);
        $this->assertEquals(115000.0, (float) $closedShift->expected_cash);
        $this->assertEquals(0.0, (float) $closedShift->difference);

        // Tolak alasan pembatalan kosong
        $this->actingAs($admin)
            ->from(route('transactions.show', $sale))
            ->post(route('transactions.cancel-completed', $sale), [
                'reason' => '   ',
            ])
            ->assertRedirect(route('transactions.show', $sale))
            ->assertSessionHasErrors('reason');

        // Admin batalkan transaksi selesai setelah shift ditutup
        $cancelResponse = $this->actingAs($admin)
            ->from(route('transactions.show', $sale))
            ->post(route('transactions.cancel-completed', $sale), [
                'reason' => 'Pelanggan retur barang keesokan hari',
            ]);

        $cancelResponse->assertRedirect(route('transactions.show', $sale))
            ->assertSessionHas('success');

        $sale->refresh();
        $payment = $sale->payment->fresh();
        $closedShift->refresh();

        $this->assertSame('cancelled', $sale->status);
        $this->assertSame($admin->id, $sale->cancelled_by);
        $this->assertNotNull($sale->cancelled_at);
        $this->assertSame('Pelanggan retur barang keesokan hari', $sale->cancellation_reason);
        $this->assertSame('refunded', $payment->payment_status);

        // Stok kembali tepat satu kali
        $this->assertSame(12, $buku->fresh()->stock);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $buku->id,
            'user_id' => $admin->id,
            'type' => 'cancellation',
            'quantity' => 3,
            'stock_before' => 9,
            'stock_after' => 12,
            'reference_type' => 'sale',
            'reference_id' => $sale->id,
        ]);

        // Shift tertutup tetap tidak berubah angkanya
        $this->assertSame('closed', $closedShift->status);
        $this->assertEquals(115000.0, (float) $closedShift->closing_cash);
        $this->assertEquals(115000.0, (float) $closedShift->expected_cash);
        $this->assertEquals(0.0, (float) $closedShift->difference);

        // Log aktivitas mencatat pengembalian kas pasca-shift
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'sale_completed_cancelled',
        ]);

        // Percobaan pembatalan kedua ditolak
        $this->actingAs($admin)
            ->from(route('transactions.show', $sale))
            ->post(route('transactions.cancel-completed', $sale), [
                'reason' => 'Percobaan pembatalan kedua',
            ])
            ->assertRedirect(route('transactions.show', $sale))
            ->assertSessionHasErrors('sale');

        try {
            app(SaleService::class)->cancelCompleted($sale->fresh(), 'Langsung ke service', $admin);
            $this->fail('Expected ValidationException on second cancellation of cancelled sale.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sale', $exception->errors());
        }

        // Stok harus tetap 12 dengan hanya satu mutasi pembatalan
        $this->assertSame(12, $buku->fresh()->stock);
        $this->assertSame(1, StockMovement::where('reference_type', 'sale')->where('reference_id', $sale->id)->where('type', 'cancellation')->count());
    }

    public function test_kasir_cannot_cancel_completed_sale_or_view_other_kasirs_transactions(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Admin Utama']);
        $kasirA = User::factory()->create(['role' => 'kasir', 'name' => 'Kasir Alpha']);
        $kasirB = User::factory()->create(['role' => 'kasir', 'name' => 'Kasir Beta']);
        $category = Category::create(['name' => 'Makanan']);
        $snack = Product::create([
            'category_id' => $category->id,
            'code' => 'MKN-999',
            'name' => 'Wafer Coklat',
            'purchase_price' => 2500,
            'selling_price' => 5000,
            'stock' => 20,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $shiftA = app(ShiftService::class)->open($kasirA, 50000);
        $shiftB = app(ShiftService::class)->open($kasirB, 50000);

        $saleA = app(SaleService::class)->createPendingCheckout($kasirA, $shiftA, [
            ['product_id' => $snack->id, 'quantity' => 1],
        ], 'cash');
        $saleA = app(SaleService::class)->confirmPayment($saleA, 'cash', 5000, null, $kasirA);

        $saleB = app(SaleService::class)->createPendingCheckout($kasirB, $shiftB, [
            ['product_id' => $snack->id, 'quantity' => 2],
        ], 'qris');

        // Kasir A tidak bisa membatalkan transaksi selesai lewat route maupun service
        $this->actingAs($kasirA)
            ->post(route('transactions.cancel-completed', $saleA), [
                'reason' => 'Kasir coba batalkan transaksi lunas',
            ])
            ->assertForbidden();
        $this->assertSame('completed', $saleA->fresh()->status);

        // Kasir A tidak bisa melihat, konfirmasi, atau membatalkan transaksi Kasir B
        $this->actingAs($kasirA)->get(route('transactions.show', $saleB))->assertForbidden();
        $this->actingAs($kasirA)->postJson("/pos/sales/{$saleB->id}/confirm-payment", [
            'method' => 'qris',
        ])->assertForbidden();
        $this->actingAs($kasirA)->postJson("/pos/sales/{$saleB->id}/cancel-pending", [
            'reason' => 'Bukan milik saya',
        ])->assertForbidden();

        // Daftar transaksi menampilkan milik sendiri untuk Kasir A dan semua untuk Admin
        $kasirIndex = $this->actingAs($kasirA)->get('/transactions');
        $kasirIndex->assertOk()
            ->assertSee($saleA->invoice_number)
            ->assertDontSee($saleB->invoice_number);
        $this->assertStringNotContainsString("\u{2014}", $kasirIndex->getContent());

        // Parameter query tidak valid di /transactions tidak memicu 500
        $this->actingAs($admin)->get('/transactions?status[]=bad&method[]=bad&start_date=invalid')->assertOk();

        $adminIndex = $this->actingAs($admin)->get('/transactions');
        $adminIndex->assertOk()
            ->assertSee($saleA->invoice_number)
            ->assertSee($saleB->invoice_number);
        $this->assertStringNotContainsString("\u{2014}", $adminIndex->getContent());

        // Filter transaksi berdasarkan status, metode bayar, kasir, dan faktur
        $this->actingAs($admin)
            ->get('/transactions?status=pending&method=qris&user_id='.$kasirB->id.'&search='.$saleB->invoice_number)
            ->assertOk()
            ->assertSee($saleB->invoice_number)
            ->assertDontSee($saleA->invoice_number);

        // Admin bisa batalkan transaksi pending Kasir B sedangkan Kasir A ditolak 403
        $this->actingAs($kasirA)
            ->post(route('transactions.cancel-pending', $saleB), ['reason' => 'Tidak sah'])
            ->assertForbidden();

        $this->actingAs($admin)
            ->from(route('transactions.show', $saleB))
            ->post(route('transactions.cancel-pending', $saleB), ['reason' => 'Dibatalkan dari detail transaksi'])
            ->assertRedirect(route('transactions.show', $saleB))
            ->assertSessionHas('success');
        $this->assertSame('cancelled', $saleB->fresh()->status);
        $this->assertSame('failed', $saleB->payment->fresh()->payment_status);

        // Jumlah query di /pos dan /transactions tetap terbatas
        $this->actingAs($kasirA);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $posPage = $this->get('/pos');
        $posQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $posPage->assertOk();
        $posHtml = $posPage->getContent();
        $this->assertStringContainsString('min-w-0', $posHtml);
        $this->assertStringContainsString('min-h-[44px]', $posHtml);
        $this->assertStringNotContainsString("\u{2014}", $posHtml);
        $this->assertLessThanOrEqual(15, count($posQueries));
    }

    public function test_cash_and_opening_cash_inputs_use_decimal_step_and_accept_non_hundred_amounts(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir', 'name' => 'Kasir Pecahan']);
        $category = Category::create(['name' => 'Alat Tulis']);
        $penghapus = Product::create([
            'category_id' => $category->id,
            'code' => 'ATK-355',
            'name' => 'Penghapus Karet',
            'purchase_price' => 2000,
            'selling_price' => 3550.25,
            'stock' => 10,
            'min_stock' => 2,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        // Input bayar tunai POS gunakan step 0.01 dan modal awal pakai step 5000
        $posHtml = $this->actingAs($kasir)->get('/pos')->assertOk()->getContent();
        $this->assertStringNotContainsString('step="100"', $posHtml);
        $this->assertMatchesRegularExpression('/id="pos-opening-cash"[^>]*step="5000"[^>]*:step="step"/s', $posHtml);
        $this->assertMatchesRegularExpression('/id="pos-cash-tendered"[^>]*step="0\.01"/s', $posHtml);

        // Buka shift dengan nominal bukan kelipatan 100 tetap berhasil
        $this->actingAs($kasir)
            ->from('/pos')
            ->post(route('shifts.open'), [
                'opening_cash' => 1234.50,
                'redirect_to' => 'pos',
            ])
            ->assertRedirect('/pos');

        $shift = app(ShiftService::class)->getActiveShift($kasir);
        $this->assertNotNull($shift);
        $this->assertEquals(1234.50, (float) $shift->opening_cash);

        // Buat transaksi pending dengan total pecahan (3550.25)
        $pendingSale = app(SaleService::class)->createPendingCheckout($kasir, $shift, [
            ['product_id' => $penghapus->id, 'quantity' => 1],
        ], 'cash');

        // Input tunai di detail transaksi juga harus gunakan step 0.01
        $showHtml = $this->actingAs($kasir)->get(route('transactions.show', $pendingSale))->assertOk()->getContent();
        $this->assertStringNotContainsString('step="100"', $showHtml);
        $this->assertMatchesRegularExpression('/id="detail-amount-paid"[^>]*step="0\.01"/s', $showHtml);

        // Bayar tunai uang pas non-kelipatan 100 lewat form web berhasil
        $this->actingAs($kasir)
            ->from(route('transactions.show', $pendingSale))
            ->post(route('transactions.confirm-payment', $pendingSale), [
                'method' => 'cash',
                'amount_paid' => 3550.25,
            ])
            ->assertRedirect(route('transactions.show', $pendingSale))
            ->assertSessionHas('success');

        $completedSale = $pendingSale->fresh('payment');
        $this->assertSame('completed', $completedSale->status);
        $this->assertSame('paid', $completedSale->payment->payment_status);
        $this->assertEquals(3550.25, (float) $completedSale->payment->amount_paid);
        $this->assertEquals(0.0, (float) $completedSale->payment->change_amount);
        $this->assertSame(9, $penghapus->fresh()->stock);

        // Cek bayar tunai dan kembalian pecahan lewat endpoint JSON POS
        $secondSale = app(SaleService::class)->createPendingCheckout($kasir, $shift, [
            ['product_id' => $penghapus->id, 'quantity' => 1],
        ], 'cash');

        $this->actingAs($kasir)
            ->postJson("/pos/sales/{$secondSale->id}/confirm-payment", [
                'method' => 'cash',
                'amount_paid' => 4000.75,
            ])
            ->assertOk()
            ->assertJsonPath('sale.status', 'completed')
            ->assertJsonPath('sale.payment.amount_paid', 4000.75)
            ->assertJsonPath('sale.payment.change_amount', 450.5);
    }

    public function test_pos_qris_expand_button_and_zoom_modal_render_only_when_qris_image_exists(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir', 'name' => 'Kasir QRIS']);
        $setting = StoreSetting::current();
        $setting->update(['qris_image' => null]);

        $withoutQris = $this->actingAs($kasir)->get('/pos')->assertOk();
        $withoutQris->assertDontSee('openQrisZoomModal', false)
            ->assertDontSee('qris-zoom-modal-title', false);

        $setting->update(['qris_image' => 'store/qris/sample-qris.png']);
        $qrisUrl = $setting->fresh()->qrisImageUrl();
        $this->assertNotNull($qrisUrl);

        $withQris = $this->actingAs($kasir)->get('/pos')->assertOk();
        $html = $withQris->getContent();

        $withQris->assertSee('openQrisZoomModal($el)', false)
            ->assertSee('aria-label="Perbesar gambar QRIS"', false)
            ->assertSee('id="qris-zoom-modal-title"', false)
            ->assertSee('closeQrisZoomModal()', false)
            ->assertSee('aria-label="Tutup perbesaran QRIS"', false)
            ->assertSee($qrisUrl, false);
        $this->assertStringNotContainsString("\u{2014}", $html);
    }
}
