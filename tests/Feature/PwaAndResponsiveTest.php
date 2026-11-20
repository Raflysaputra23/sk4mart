<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PwaAndResponsiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_pwa_manifest_service_worker_and_offline_page_are_served(): void
    {
        $manifestResponse = $this->get('/manifest.webmanifest');
        $manifestResponse->assertOk();

        $manifest = json_decode($manifestResponse->getContent(), true);
        $this->assertIsArray($manifest);
        $this->assertStringContainsString('SK4MART', $manifest['name'] ?? '');
        $this->assertSame('SK4MART', $manifest['short_name'] ?? null);
        $this->assertSame('#0072CE', $manifest['theme_color'] ?? null);
        $this->assertSame('#F8FAFC', $manifest['background_color'] ?? null);
        $this->assertSame('standalone', $manifest['display'] ?? null);
        $this->assertSame('/', $manifest['start_url'] ?? null);

        $iconSources = array_column($manifest['icons'] ?? [], 'src');
        $iconPaths = array_map(static fn (string $src): string => (string) parse_url($src, PHP_URL_PATH), $iconSources);
        $this->assertContains('/icons/icon-192.png', $iconPaths);
        $this->assertContains('/icons/icon-512.png', $iconPaths);
        foreach ($iconSources as $src) {
            $this->get($src)->assertOk();
        }

        $swResponse = $this->get('/sw.js');
        $swResponse->assertOk();
        $swContent = $swResponse->getContent();
        $this->assertStringContainsString('/offline.html', $swContent);
        $this->assertStringContainsString('/build/assets/', $swContent);
        $this->assertStringContainsString('/icons/', $swContent);
        $this->assertStringContainsString('/pos', $swContent);

        $offlineResponse = $this->get('/offline.html');
        $offlineResponse->assertOk()
            ->assertSee('SK4MART')
            ->assertSee('Coba Muat Ulang');

        $icon192Path = public_path('icons/icon-192.png');
        $icon512Path = public_path('icons/icon-512.png');
        $this->assertFileExists($icon192Path);
        $this->assertFileExists($icon512Path);

        $size192 = getimagesize($icon192Path);
        $size512 = getimagesize($icon512Path);
        $this->assertSame(192, $size192[0]);
        $this->assertSame(192, $size192[1]);
        $this->assertSame(IMAGETYPE_PNG, $size192[2]);
        $this->assertSame(512, $size512[0]);
        $this->assertSame(512, $size512[1]);
        $this->assertSame(IMAGETYPE_PNG, $size512[2]);

        $this->get('/icons/icon-192.png')->assertOk();
        $this->get('/icons/icon-512.png')->assertOk();
    }

    public function test_layouts_include_pwa_head_links_and_responsive_mobile_drawer_markup(): void
    {
        $loginResponse = $this->get('/login');
        $loginResponse->assertOk();
        $loginHtml = $loginResponse->getContent();

        $this->assertStringContainsString('<html lang="id">', $loginHtml);
        $this->assertStringContainsString('href="/manifest.webmanifest"', $loginHtml);
        $this->assertStringContainsString('content="#0072CE"', $loginHtml);
        $this->assertStringNotContainsString('user-scalable=no', $loginHtml);
        $this->assertStringNotContainsString('maximum-scale=1', $loginHtml);
        $this->assertStringNotContainsString("\u{2014}", $loginHtml);

        $admin = User::factory()->admin()->create();
        $appResponse = $this->actingAs($admin)->get('/dashboard');
        $appResponse->assertOk();
        $appHtml = $appResponse->getContent();

        $this->assertStringContainsString('<html lang="id">', $appHtml);
        $this->assertStringContainsString('href="/manifest.webmanifest"', $appHtml);
        $this->assertStringContainsString('content="#0072CE"', $appHtml);
        $this->assertStringContainsString('id="mobile-sidebar"', $appHtml);
        $this->assertStringContainsString('aria-controls="mobile-sidebar"', $appHtml);
        $this->assertStringContainsString('keydown.escape', $appHtml);
        $this->assertStringContainsString('aria-expanded', $appHtml);
        $this->assertStringContainsString('href="#main-content"', $appHtml);
        $this->assertStringContainsString('<main id="main-content"', $appHtml);
        $this->assertStringContainsString('min-h-[44px]', $appHtml);
        $this->assertStringNotContainsString('user-scalable=no', $appHtml);
        $this->assertStringNotContainsString("\u{2014}", $appHtml);
    }
}
