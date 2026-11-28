<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\StoreSetting;
use App\Models\User;
use App\Services\SaleService;
use App\Services\ShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StoreSettingsAndReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_update_store_settings_qris_logo_and_receipt_customization(): void
    {
        Storage::fake('public');

        $admin = User::factory()->admin()->create(['name' => 'Admin SK4MART']);
        $initial = StoreSetting::current();
        $this->assertSame('SK4MART', $initial->store_name);

        $settingsPage = $this->actingAs($admin)->get('/settings');
        $settingsPage->assertOk()
            ->assertSee('Pengaturan Toko')
            ->assertSee('name="store_name"', false)
            ->assertSee('name="address"', false)
            ->assertSee('name="phone"', false)
            ->assertSee('name="logo"', false)
            ->assertSee('name="qris_image"', false)
            ->assertSee('name="receipt_title"', false)
            ->assertSee('name="receipt_footer"', false)
            ->assertSee('name="show_logo_on_receipt"', false)
            ->assertSee('name="auto_print_receipt"', false)
            ->assertSee('name="receipt_paper_size"', false)
            ->assertSee('Live Preview Struk')
            ->assertSee('KamartPrinter');
        $this->assertStringNotContainsString("\u{2014}", $settingsPage->getContent());

        $logo = UploadedFile::fake()->image('sk4mart-logo.png', 240, 240);
        $qris = UploadedFile::fake()->image('sk4mart-qris.webp', 360, 360);

        $response = $this->actingAs($admin)
            ->from('/settings')
            ->put('/settings', [
                'store_name' => 'SK4MART TEFA SMKN 1',
                'address' => "Jl. Pendidikan No. 45\nGedung Business Center",
                'phone' => '021-5550199',
                'logo' => $logo,
                'qris_image' => $qris,
                'receipt_title' => 'SK4MART TEFA CENTER',
                'receipt_footer' => "Terima kasih telah berbelanja.\nBarang yang dibeli tidak dapat dikembalikan.",
                'show_logo_on_receipt' => '0',
                'auto_print_receipt' => '0',
                'receipt_paper_size' => '80mm',
            ]);

        $response->assertRedirect('/settings')
            ->assertSessionHas('success');

        $updated = StoreSetting::current()->fresh();
        $this->assertSame('SK4MART TEFA SMKN 1', $updated->store_name);
        $this->assertSame("Jl. Pendidikan No. 45\nGedung Business Center", $updated->address);
        $this->assertSame('021-5550199', $updated->phone);
        $this->assertSame('SK4MART TEFA CENTER', $updated->receipt_title);
        $this->assertSame("Terima kasih telah berbelanja.\nBarang yang dibeli tidak dapat dikembalikan.", $updated->receipt_footer);
        $this->assertFalse($updated->show_logo_on_receipt);
        $this->assertFalse($updated->auto_print_receipt);
        $this->assertSame('80mm', $updated->receipt_paper_size);

        $this->assertNotNull($updated->logo);
        $this->assertNotNull($updated->qris_image);
        $this->assertStringStartsWith('store/logo/', $updated->logo);
        $this->assertStringStartsWith('store/qris/', $updated->qris_image);
        Storage::disk('public')->assertExists($updated->logo);
        Storage::disk('public')->assertExists($updated->qris_image);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'store_setting_updated',
        ]);

        // Ganti logo dan QRIS menghapus file lama serta menyalakan ulang toggle
        $oldLogo = $updated->logo;
        $oldQris = $updated->qris_image;
        $newLogo = UploadedFile::fake()->image('sk4mart-logo-2.jpg', 200, 200);
        $newQris = UploadedFile::fake()->image('sk4mart-qris-2.png', 300, 300);

        $this->actingAs($admin)
            ->from('/settings')
            ->put('/settings', [
                'store_name' => 'SK4MART TEFA SMKN 1',
                'address' => 'Jl. Pendidikan No. 45',
                'phone' => '021-5550199',
                'logo' => $newLogo,
                'qris_image' => $newQris,
                'receipt_title' => 'SK4MART TEFA CENTER',
                'receipt_footer' => 'Terima kasih.',
                'show_logo_on_receipt' => '1',
                'auto_print_receipt' => '1',
                'receipt_paper_size' => '58mm',
            ])
            ->assertRedirect('/settings');

        $reupdated = StoreSetting::current()->fresh();
        $this->assertNotSame($oldLogo, $reupdated->logo);
        $this->assertNotSame($oldQris, $reupdated->qris_image);
        Storage::disk('public')->assertMissing($oldLogo);
        Storage::disk('public')->assertMissing($oldQris);
        Storage::disk('public')->assertExists($reupdated->logo);
        Storage::disk('public')->assertExists($reupdated->qris_image);
        $this->assertTrue($reupdated->show_logo_on_receipt);
        $this->assertTrue($reupdated->auto_print_receipt);
        $this->assertSame('58mm', $reupdated->receipt_paper_size);
    }

    public function test_admin_can_remove_store_logo_and_qris_image_and_invalid_settings_are_rejected(): void
    {
        Storage::fake('public');

        $admin = User::factory()->admin()->create();
        $logo = UploadedFile::fake()->image('logo.png', 180, 180);
        $qris = UploadedFile::fake()->image('qris.png', 240, 240);

        $this->actingAs($admin)->put('/settings', [
            'store_name' => 'SK4MART',
            'address' => 'Jl. Sekolah 1',
            'phone' => '08123456789',
            'logo' => $logo,
            'qris_image' => $qris,
            'receipt_title' => 'SK4MART - BUSINESS CENTER',
            'receipt_footer' => 'Sampai jumpa kembali.',
            'show_logo_on_receipt' => '1',
            'auto_print_receipt' => '1',
            'receipt_paper_size' => '58mm',
        ])->assertRedirect('/settings');

        $setting = StoreSetting::current()->fresh();
        $storedLogo = $setting->logo;
        $storedQris = $setting->qris_image;
        Storage::disk('public')->assertExists($storedLogo);
        Storage::disk('public')->assertExists($storedQris);

        // Kiriman tidak valid ditolak dan file lama tetap aman
        $this->actingAs($admin)
            ->from('/settings')
            ->put('/settings', [
                'store_name' => '',
                'receipt_title' => '',
                'receipt_paper_size' => 'A4',
                'logo' => UploadedFile::fake()->create('bukan-gambar.pdf', 120, 'application/pdf'),
                'qris_image' => UploadedFile::fake()->create('bukan-qris.txt', 20, 'text/plain'),
            ])
            ->assertRedirect('/settings')
            ->assertSessionHasErrors(['store_name', 'receipt_title', 'receipt_paper_size', 'logo', 'qris_image']);

        $afterInvalid = StoreSetting::current()->fresh();
        $this->assertSame($storedLogo, $afterInvalid->logo);
        $this->assertSame($storedQris, $afterInvalid->qris_image);
        Storage::disk('public')->assertExists($storedLogo);
        Storage::disk('public')->assertExists($storedQris);

        // Hapus gambar lama dan kosongkan footer berhasil tanpa error null database
        $this->actingAs($admin)
            ->from('/settings')
            ->put('/settings', [
                'store_name' => 'SK4MART Utama',
                'address' => '',
                'phone' => '',
                'remove_logo' => '1',
                'remove_qris_image' => '1',
                'receipt_title' => 'SK4MART UTAMA',
                'receipt_footer' => '',
                'show_logo_on_receipt' => '1',
                'auto_print_receipt' => '0',
                'receipt_paper_size' => '80mm',
            ])
            ->assertRedirect('/settings')
            ->assertSessionHas('success');

        $cleaned = StoreSetting::current()->fresh();
        $this->assertNull($cleaned->logo);
        $this->assertNull($cleaned->qris_image);
        $this->assertSame('', $cleaned->receipt_footer);
        Storage::disk('public')->assertMissing($storedLogo);
        Storage::disk('public')->assertMissing($storedQris);
    }

    public function test_kasir_cannot_access_store_settings_but_can_fetch_receipt_data_for_own_paid_sale(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Budi Admin']);
        $kasirA = User::factory()->create(['role' => 'kasir', 'name' => 'Siti Kasir']);
        $kasirB = User::factory()->create(['role' => 'kasir', 'name' => 'Dina Kasir']);

        $category = Category::create(['name' => 'Alat Tulis']);
        $pulpen = Product::create([
            'category_id' => $category->id,
            'code' => 'ATK-01',
            'name' => 'Pulpen Biru',
            'purchase_price' => 1500,
            'selling_price' => 3000,
            'stock' => 20,
            'min_stock' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $shiftService = app(ShiftService::class);
        $saleService = app(SaleService::class);

        $shiftA = $shiftService->open($kasirA, 50000);
        $shiftB = $shiftService->open($kasirB, 50000);

        $paidSaleA = $saleService->createPendingCheckout($kasirA, $shiftA, [
            ['product_id' => $pulpen->id, 'quantity' => 3],
        ], 'cash');
        $paidSaleA = $saleService->confirmPayment($paidSaleA, 'cash', 10000, null, $kasirA);

        $pendingSaleA = $saleService->createPendingCheckout($kasirA, $shiftA, [
            ['product_id' => $pulpen->id, 'quantity' => 1],
        ], 'qris');

        $paidSaleB = $saleService->createPendingCheckout($kasirB, $shiftB, [
            ['product_id' => $pulpen->id, 'quantity' => 2],
        ], 'qris');
        $paidSaleB = $saleService->confirmPayment($paidSaleB, 'qris', 0, 'RRN-8899', $kasirB);

        StoreSetting::current()->update([
            'store_name' => 'SK4MART RPL',
            'address' => 'Gedung BDP Lt. 1',
            'phone' => '021-889977',
            'receipt_title' => 'SK4MART BDP',
            'receipt_footer' => 'Simpan struk ini.',
            'show_logo_on_receipt' => true,
            'auto_print_receipt' => true,
            'receipt_paper_size' => '58mm',
        ]);

        // Kasir dilarang mengakses GET maupun PUT halaman pengaturan
        $this->actingAs($kasirA)->get('/settings')->assertForbidden();
        $this->actingAs($kasirA)->put('/settings', [
            'store_name' => 'Hacked Store',
            'receipt_title' => 'HACKED',
            'receipt_paper_size' => '58mm',
        ])->assertForbidden();
        $this->assertSame('SK4MART RPL', StoreSetting::current()->fresh()->store_name);

        // Kasir A bisa mengambil data JSON struk untuk transaksi miliknya yang lunas
        $receiptJson = $this->actingAs($kasirA)->getJson("/transactions/{$paidSaleA->id}/receipt-data");
        $receiptJson->assertOk()
            ->assertJsonPath('sale.id', $paidSaleA->id)
            ->assertJsonPath('sale.invoice_number', $paidSaleA->invoice_number)
            ->assertJsonPath('sale.user.name', 'Siti Kasir')
            ->assertJsonPath('sale.payment.method', 'cash')
            ->assertJsonPath('sale.payment.payment_status', 'paid')
            ->assertJsonPath('sale.payment.amount_paid', 10000)
            ->assertJsonPath('sale.payment.change_amount', 1000)
            ->assertJsonPath('sale.items.0.product_name', 'Pulpen Biru')
            ->assertJsonPath('sale.items.0.quantity', 3)
            ->assertJsonPath('sale.items.0.subtotal', 9000)
            ->assertJsonPath('store_setting.store_name', 'SK4MART RPL')
            ->assertJsonPath('store_setting.address', 'Gedung BDP Lt. 1')
            ->assertJsonPath('store_setting.phone', '021-889977')
            ->assertJsonPath('store_setting.receipt_title', 'SK4MART BDP')
            ->assertJsonPath('store_setting.receipt_footer', 'Simpan struk ini.')
            ->assertJsonPath('store_setting.show_logo_on_receipt', true)
            ->assertJsonPath('store_setting.auto_print_receipt', true)
            ->assertJsonPath('store_setting.receipt_paper_size', '58mm')
            ->assertJsonPath('auto_print_receipt', true)
            ->assertJsonPath('receipt_paper_size', '58mm')
            ->assertJsonPath('print_url', route('transactions.print', $paidSaleA))
            ->assertJsonPath('receipt_url', route('transactions.show', $paidSaleA));

        // Kasir A ditolak 403 saat mengakses data atau cetak struk milik Kasir B
        $this->actingAs($kasirA)->getJson("/transactions/{$paidSaleB->id}/receipt-data")->assertForbidden();
        $this->actingAs($kasirA)->get("/transactions/{$paidSaleB->id}/print")->assertForbidden();

        // Admin bisa mengambil data JSON struk milik kasir mana pun yang lunas
        $this->actingAs($admin)->getJson("/transactions/{$paidSaleB->id}/receipt-data")
            ->assertOk()
            ->assertJsonPath('sale.invoice_number', $paidSaleB->invoice_number);

        // Transaksi belum lunas tidak bisa mencetak atau mengambil data struk
        $this->actingAs($kasirA)->getJson("/transactions/{$pendingSaleA->id}/receipt-data")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Struk hanya tersedia untuk transaksi yang sudah lunas.');

        $this->actingAs($kasirA)->get("/transactions/{$pendingSaleA->id}/print")
            ->assertRedirect(route('transactions.show', $pendingSaleA))
            ->assertSessionHas('error');
    }

    public function test_receipt_print_view_applies_58mm_or_80mm_paper_size_and_custom_header_footer(): void
    {
        Storage::fake('public');

        $admin = User::factory()->admin()->create(['name' => 'Admin Struk']);
        $kasir = User::factory()->create(['role' => 'kasir', 'name' => 'Rani Kasir']);
        $category = Category::create(['name' => 'Snack']);
        $snack = Product::create([
            'category_id' => $category->id,
            'code' => 'SNK-01',
            'name' => 'Keripik Singkong',
            'purchase_price' => 4000,
            'selling_price' => 6500,
            'stock' => 30,
            'min_stock' => 5,
            'unit' => 'bungkus',
            'is_active' => true,
        ]);

        $shift = app(ShiftService::class)->open($kasir, 100000);
        $saleService = app(SaleService::class);
        $sale = $saleService->createPendingCheckout($kasir, $shift, [
            ['product_id' => $snack->id, 'quantity' => 2],
        ], 'cash');
        $sale = $saleService->confirmPayment($sale, 'cash', 15000, null, $kasir);

        $logo = UploadedFile::fake()->image('store-logo.png', 160, 160);
        $this->actingAs($admin)->put('/settings', [
            'store_name' => 'SK4MART Nusantara',
            'address' => 'Jl. Merdeka No. 10, Bandung',
            'phone' => '022-776655',
            'logo' => $logo,
            'receipt_title' => 'STRUK RESMI SK4MART 58MM',
            'receipt_footer' => 'Terima kasih sudah berbelanja di SK4MART Nusantara!',
            'show_logo_on_receipt' => '1',
            'auto_print_receipt' => '1',
            'receipt_paper_size' => '58mm',
        ])->assertRedirect('/settings');

        $setting58 = StoreSetting::current()->fresh();
        $logoUrl = $setting58->logoUrl();

        $print58 = $this->actingAs($kasir)->get("/transactions/{$sale->id}/print");
        $print58->assertOk()
            ->assertSee('receipt-paper-58mm')
            ->assertSee('58mm')
            ->assertSee('STRUK RESMI SK4MART 58MM')
            ->assertSee('Jl. Merdeka No. 10, Bandung')
            ->assertSee('022-776655')
            ->assertSee($logoUrl, false)
            ->assertSee($sale->invoice_number)
            ->assertSee('Rani Kasir')
            ->assertSee('Keripik Singkong')
            ->assertSee('13.000')
            ->assertSee('15.000')
            ->assertSee('2.000')
            ->assertSee('Terima kasih sudah berbelanja di SK4MART Nusantara!');
        $this->assertStringNotContainsString("\u{2014}", $print58->getContent());

        // Ubah ke ukuran 80mm dan sembunyikan logo pada struk
        $this->actingAs($admin)->put('/settings', [
            'store_name' => 'SK4MART Nusantara',
            'address' => 'Jl. Merdeka No. 10, Bandung',
            'phone' => '022-776655',
            'receipt_title' => 'STRUK RESMI SK4MART 80MM',
            'receipt_footer' => 'Layanan Komplain: 022-776655',
            'show_logo_on_receipt' => '0',
            'auto_print_receipt' => '0',
            'receipt_paper_size' => '80mm',
        ])->assertRedirect('/settings');

        $print80 = $this->actingAs($kasir)->get("/transactions/{$sale->id}/print");
        $print80->assertOk()
            ->assertSee('receipt-paper-80mm')
            ->assertSee('80mm')
            ->assertSee('STRUK RESMI SK4MART 80MM')
            ->assertSee('Layanan Komplain: 022-776655')
            ->assertDontSee($logoUrl, false);
        $this->assertStringNotContainsString("\u{2014}", $print80->getContent());

        // CSS cetak membatasi lebar struk agar pas dengan margin halaman 54mm atau 74mm
        $appCss = file_get_contents(resource_path('css/app.css'));
        $this->assertIsString($appCss);
        $this->assertStringContainsString('max-width: 54mm !important;', $appCss);
        $this->assertStringContainsString('max-width: 74mm !important;', $appCss);
        $this->assertStringNotContainsString('width: 58mm !important;', $appCss);
        $this->assertStringNotContainsString('width: 80mm !important;', $appCss);
    }

    public function test_pos_and_transaction_confirm_payment_return_print_url_and_printer_bridge_hooks(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir', 'name' => 'Tono Kasir']);
        $category = Category::create(['name' => 'Minuman']);
        $teh = Product::create([
            'category_id' => $category->id,
            'code' => 'MNM-09',
            'name' => 'Teh Botol',
            'purchase_price' => 3000,
            'selling_price' => 5000,
            'stock' => 15,
            'min_stock' => 3,
            'unit' => 'botol',
            'is_active' => true,
        ]);

        $shift = app(ShiftService::class)->open($kasir, 50000);
        $saleService = app(SaleService::class);

        $salePos = $saleService->createPendingCheckout($kasir, $shift, [
            ['product_id' => $teh->id, 'quantity' => 2],
        ], 'cash');

        $posConfirm = $this->actingAs($kasir)->postJson("/pos/sales/{$salePos->id}/confirm-payment", [
            'method' => 'cash',
            'amount_paid' => 10000,
        ]);
        $posConfirm->assertOk()
            ->assertJsonPath('print_url', route('transactions.print', $salePos))
            ->assertJsonPath('receipt_url', route('transactions.show', $salePos))
            ->assertJsonPath('store_setting.receipt_paper_size', '58mm');

        $saleDetail = $saleService->createPendingCheckout($kasir, $shift, [
            ['product_id' => $teh->id, 'quantity' => 1],
        ], 'qris');

        $txConfirm = $this->actingAs($kasir)->postJson("/transactions/{$saleDetail->id}/confirm-payment", [
            'method' => 'qris',
            'reference_number' => 'RRN-123',
        ]);
        $txConfirm->assertOk()
            ->assertJsonPath('print_url', route('transactions.print', $saleDetail))
            ->assertJsonPath('receipt_url', route('transactions.show', $saleDetail))
            ->assertJsonPath('store_setting.store_name', 'SK4MART');

        $detailHtml = $this->actingAs($kasir)->get("/transactions/{$salePos->id}");
        $detailHtml->assertOk()
            ->assertSee('Cetak Struk Thermal')
            ->assertSee('Cetak via Dialog Sistem')
            ->assertSee(route('transactions.receipt-data', $salePos), false)
            ->assertSee(route('transactions.print', $salePos), false);
        $this->assertStringNotContainsString("\u{2014}", $detailHtml->getContent());

        $posHtml = $this->actingAs($kasir)->get('/pos');
        $posHtml->assertOk()
            ->assertSee('Cetak via Dialog Sistem')
            ->assertSee('Hubungkan Printer');
        $this->assertStringNotContainsString("\u{2014}", $posHtml->getContent());
    }
}
