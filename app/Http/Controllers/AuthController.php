<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function showLogin(): View
    {
        return view('auth.login');
    }

    public function login(LoginRequest $request): RedirectResponse
    {
        $username = trim((string) $request->validated('username'));
        $password = (string) $request->validated('password');
        $remember = $request->boolean('remember');

        $user = User::query()->where('username', $username)->first();

        if ($user && ! $user->is_active && Hash::check($password, $user->password)) {
            return back()
                ->withErrors(['username' => 'Akun Anda tidak aktif. Hubungi Admin.'])
                ->onlyInput('username');
        }

        $authenticated = Auth::attempt([
            'username' => $username,
            'password' => $password,
            'is_active' => true,
        ], $remember);

        if (! $authenticated) {
            return back()
                ->withErrors(['username' => 'Username atau password salah.'])
                ->onlyInput('username');
        }

        $request->session()->regenerate();

        ActivityLogger::log(
            $request->user(),
            'login',
            'Pengguna berhasil masuk ke sistem SK4MART.',
            $request->ip()
        );

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user) {
            ActivityLogger::log(
                $user,
                'logout',
                'Pengguna keluar dari sistem SK4MART.',
                $request->ip()
            );
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('status', 'Anda berhasil keluar dari sistem.');
    }
}
