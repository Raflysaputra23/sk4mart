<?php

namespace Tests\Feature;

use App\Models\CashShift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosFocusModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_without_open_shift_keeps_normal_layout(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir']);

        $this->actingAs($kasir)->get('/pos')
            ->assertOk()
            ->assertSee('Navigasi samping desktop')
            ->assertSee('id="mobile-sidebar"', false)
            ->assertSee('Riwayat Transaksi')
            ->assertSee('Shift kasir belum dibuka')
            ->assertSee('kamartShell({ focus: false })', false)
            ->assertDontSee('enterPosLandscapeMode()')
            ->assertDontSee('Keluar POS')
            ->assertDontSee('Layar Penuh');
    }

    public function test_pos_with_open_shift_hides_sidebar_and_shows_exit_link(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir']);
        CashShift::create([
            'user_id' => $kasir->id,
            'opening_cash' => 50000,
            'opened_at' => now(),
            'status' => 'open',
        ]);

        $response = $this->actingAs($kasir)->get('/pos');

        $response->assertOk()
            ->assertDontSee('Navigasi samping desktop')
            ->assertDontSee('id="mobile-sidebar"', false)
            ->assertDontSee('Riwayat Transaksi')
            ->assertDontSee('Tambah barang ke keranjang')
            ->assertSee('kamartShell({ focus: true })', false)
            ->assertSee('exitPosMode()')
            ->assertSee('enterPosLandscapeMode()')
            ->assertSee('md:grid-cols-12')
            ->assertSee('Keluar POS')
            ->assertSee('href="'.route('dashboard').'"', false)
            ->assertSee('Shift Aktif')
            ->assertSee('Status koneksi printer thermal')
            ->assertSee('Layar Penuh')
            ->assertSee('<h1', false);
        $this->assertStringNotContainsString('max-w-7xl', $response->getContent());
    }

    public function test_other_pages_keep_sidebar_while_shift_is_open(): void
    {
        $kasir = User::factory()->create(['role' => 'kasir']);
        CashShift::create([
            'user_id' => $kasir->id,
            'opening_cash' => 50000,
            'opened_at' => now(),
            'status' => 'open',
        ]);

        $this->actingAs($kasir)->get('/dashboard')
            ->assertOk()
            ->assertSee('Navigasi samping desktop')
            ->assertSee('kamartShell({ focus: false })', false)
            ->assertDontSee('enterPosLandscapeMode()')
            ->assertDontSee('Keluar POS')
            ->assertDontSee('Layar Penuh');
    }
}
