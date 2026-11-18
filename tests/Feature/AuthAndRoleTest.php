<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthAndRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_root_redirects_guests_to_login_and_authenticated_users_to_dashboard(): void
    {
        $this->get('/')->assertRedirect('/login');

        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/')
            ->assertRedirect('/dashboard');
    }

    public function test_valid_admin_and_kasir_can_login_and_inactive_or_wrong_password_is_rejected(): void
    {
        $admin = User::factory()->admin()->create([
            'name' => 'Administrator Kamart',
            'username' => 'admin',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);

        $kasir = User::factory()->create([
            'name' => 'Kasir Kamart',
            'username' => 'kasir',
            'password' => Hash::make('password'),
            'role' => 'kasir',
            'is_active' => true,
        ]);

        $inactive = User::factory()->inactive()->create([
            'name' => 'Kasir Nonaktif',
            'username' => 'kasir_nonaktif',
            'password' => Hash::make('password'),
            'role' => 'kasir',
        ]);

        $this->get('/login')
            ->assertOk()
            ->assertSee('Kamart')
            ->assertSee('name="username"', false)
            ->assertSee('name="password"', false);

        // Wrong password is rejected
        $this->from('/login')
            ->post('/login', [
                'username' => 'admin',
                'password' => 'salah-banget',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('username');
        $this->assertGuest();

        // Inactive user with valid credentials is rejected with specific Indonesian message
        $this->from('/login')
            ->post('/login', [
                'username' => $inactive->username,
                'password' => 'password',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors([
                'username' => 'Akun Anda tidak aktif. Hubungi Admin.',
            ]);
        $this->assertGuest();

        // Valid admin login succeeds and logs activity
        $this->post('/login', [
            'username' => 'admin',
            'password' => 'password',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($admin);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'login',
        ]);

        // Authenticated user visiting /login redirects to /dashboard
        $this->get('/login')->assertRedirect('/dashboard');

        // Logout clears session and logs activity
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'activity' => 'logout',
        ]);

        // Valid kasir login succeeds
        $this->post('/login', [
            'username' => 'kasir',
            'password' => 'password',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($kasir);
    }

    public function test_kasir_is_forbidden_from_admin_routes_with_403(): void
    {
        $admin = User::factory()->admin()->create();
        $kasir = User::factory()->create(['role' => 'kasir']);

        $kasirAllowed = [
            '/dashboard',
            '/pos',
            '/products',
            '/transactions',
            '/shifts',
        ];

        foreach ($kasirAllowed as $uri) {
            $this->actingAs($kasir)->get($uri)->assertOk();
        }

        $adminOnly = [
            '/products/create',
            '/categories',
            '/stock',
            '/reports',
            '/users',
            '/settings',
            '/activity-logs',
        ];

        foreach ($adminOnly as $uri) {
            $this->actingAs($kasir)->get($uri)->assertForbidden();
            $this->actingAs($admin)->get($uri)->assertOk();
        }
    }

    public function test_guest_is_redirected_to_login_from_internal_pages(): void
    {
        $protectedRoutes = [
            '/dashboard',
            '/pos',
            '/products',
            '/products/create',
            '/categories',
            '/stock',
            '/transactions',
            '/shifts',
            '/reports',
            '/users',
            '/settings',
            '/activity-logs',
        ];

        foreach ($protectedRoutes as $uri) {
            $this->get($uri)->assertRedirect('/login');
        }

        $this->post('/logout')->assertRedirect('/login');
    }

    public function test_app_shell_renders_role_filtered_navigation_and_printer_badge(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Budi Admin']);
        $kasir = User::factory()->create(['name' => 'Siti Kasir', 'role' => 'kasir']);

        $kasirResponse = $this->actingAs($kasir)->get('/dashboard');
        $kasirResponse->assertOk()
            ->assertSee('Siti Kasir')
            ->assertSee('Kasir')
            ->assertSee('Mode Cetak Sistem / Belum Terhubung')
            ->assertSee('data-pwa-install', false)
            ->assertSee('href="'.url('/pos').'"', false)
            ->assertSee('href="'.url('/products').'"', false)
            ->assertSee('href="'.url('/transactions').'"', false)
            ->assertSee('href="'.url('/shifts').'"', false)
            ->assertDontSee('href="'.url('/reports').'"', false)
            ->assertDontSee('href="'.url('/users').'"', false)
            ->assertDontSee('href="'.url('/settings').'"', false)
            ->assertDontSee('href="'.url('/activity-logs').'"', false)
            ->assertDontSee('href="'.url('/stock').'"', false)
            ->assertDontSee('href="'.url('/categories').'"', false);

        $adminResponse = $this->actingAs($admin)->get('/dashboard');
        $adminResponse->assertOk()
            ->assertSee('Budi Admin')
            ->assertSee('Admin')
            ->assertSee('href="'.url('/reports').'"', false)
            ->assertSee('href="'.url('/users').'"', false)
            ->assertSee('href="'.url('/settings').'"', false)
            ->assertSee('href="'.url('/activity-logs').'"', false)
            ->assertSee('href="'.url('/stock').'"', false)
            ->assertSee('href="'.url('/categories').'"', false);
    }

    public function test_deactivated_user_is_logged_out_on_protected_route_access(): void
    {
        $inactive = User::factory()->inactive()->create(['role' => 'kasir']);

        $this->actingAs($inactive)
            ->get('/dashboard')
            ->assertRedirect('/login')
            ->assertSessionHasErrors([
                'username' => 'Akun Anda tidak aktif. Hubungi Admin.',
            ]);

        $this->assertGuest();
    }
}
