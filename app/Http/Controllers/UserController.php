<?php

namespace App\Http\Controllers;

use App\Http\Requests\ResetUserPasswordRequest;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        $search = $this->safeQueryString($request, 'search');
        $escapedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);

        $roleRaw = $this->safeQueryString($request, 'role');
        $roleFilter = in_array($roleRaw, ['admin', 'kasir'], true) ? $roleRaw : '';

        $statusRaw = $this->safeQueryString($request, 'status');
        $statusFilter = in_array($statusRaw, ['active', 'inactive'], true) ? $statusRaw : '';

        $users = User::query()
            ->when($search !== '', function ($query) use ($escapedSearch): void {
                $query->where(function ($subQuery) use ($escapedSearch): void {
                    $subQuery->where('name', 'ilike', "%{$escapedSearch}%")
                        ->orWhere('username', 'ilike', "%{$escapedSearch}%");
                });
            })
            ->when($roleFilter !== '', fn ($query) => $query->where('role', $roleFilter))
            ->when($statusFilter === 'active', fn ($query) => $query->where('is_active', true))
            ->when($statusFilter === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderByDesc('is_active')
            ->orderBy('role')
            ->orderBy('name')
            ->paginate(15)
            ->appends(array_filter([
                'search' => $search !== '' ? $search : null,
                'role' => $roleFilter !== '' ? $roleFilter : null,
                'status' => $statusFilter !== '' ? $statusFilter : null,
            ], fn ($value): bool => $value !== null));

        $counts = DB::table('users')
            ->selectRaw("
                COUNT(*) as total_users,
                COALESCE(SUM(CASE WHEN is_active = true THEN 1 ELSE 0 END), 0) as active_users,
                COALESCE(SUM(CASE WHEN role = 'admin' AND is_active = true THEN 1 ELSE 0 END), 0) as active_admins,
                COALESCE(SUM(CASE WHEN role = 'kasir' AND is_active = true THEN 1 ELSE 0 END), 0) as active_kasirs
            ")
            ->first();

        return view('users.index', [
            'users' => $users,
            'stats' => [
                'total' => (int) ($counts->total_users ?? 0),
                'active' => (int) ($counts->active_users ?? 0),
                'active_admins' => (int) ($counts->active_admins ?? 0),
                'active_kasirs' => (int) ($counts->active_kasirs ?? 0),
            ],
            'filters' => [
                'search' => $search,
                'role' => $roleFilter,
                'status' => $statusFilter,
            ],
        ]);
    }

    public function create(): View
    {
        return view('users.create');
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $isActive = $request->has('is_active') ? $request->boolean('is_active') : true;

        $created = DB::transaction(function () use ($request, $data, $isActive): User {
            $user = User::create([
                'name' => (string) $data['name'],
                'username' => (string) $data['username'],
                'email' => $data['email'] ?? null,
                'role' => (string) $data['role'],
                'is_active' => $isActive,
                'password' => Hash::make((string) $data['password']),
            ]);

            $roleLabel = $user->isAdmin() ? 'Admin' : 'Kasir';

            ActivityLogger::log(
                $request->user(),
                'user_created',
                "Menambahkan akun pengguna {$user->name} ({$user->username}) dengan peran {$roleLabel}."
            );

            return $user;
        });

        return redirect()
            ->route('users.index')
            ->with('success', "Akun pengguna \"{$created->name}\" berhasil dibuat.");
    }

    public function edit(User $user): View
    {
        $activeAdminCount = User::query()
            ->where('role', 'admin')
            ->where('is_active', true)
            ->count();

        $isLastActiveAdmin = $user->role === 'admin' && (bool) $user->is_active && $activeAdminCount <= 1;

        return view('users.edit', [
            'managedUser' => $user,
            'isLastActiveAdmin' => $isLastActiveAdmin,
        ]);
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $data = $request->validated();

        $updated = DB::transaction(function () use ($request, $user, $data): User {
            $activeAdmins = User::query()
                ->where('role', 'admin')
                ->where('is_active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedUser = User::query()
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $newRole = (string) $data['role'];
            $newIsActive = $request->has('is_active')
                ? $request->boolean('is_active')
                : (bool) $lockedUser->is_active;

            $wasActiveAdmin = $lockedUser->role === 'admin' && (bool) $lockedUser->is_active;
            $willRemainActiveAdmin = $newRole === 'admin' && $newIsActive;

            if ($wasActiveAdmin && ! $willRemainActiveAdmin && $activeAdmins->count() <= 1) {
                $errorField = $newRole !== 'admin' ? 'role' : 'is_active';

                throw ValidationException::withMessages([
                    $errorField => 'Admin aktif terakhir tidak dapat dinonaktifkan atau diubah perannya menjadi Kasir.',
                ]);
            }

            $lockedUser->update([
                'name' => (string) $data['name'],
                'username' => (string) $data['username'],
                'email' => $data['email'] ?? null,
                'role' => $newRole,
                'is_active' => $newIsActive,
            ]);

            $roleLabel = $lockedUser->isAdmin() ? 'Admin' : 'Kasir';
            $statusLabel = $lockedUser->is_active ? 'Aktif' : 'Nonaktif';

            ActivityLogger::log(
                $request->user(),
                'user_updated',
                "Memperbarui akun pengguna {$lockedUser->name} ({$lockedUser->username}, peran {$roleLabel}, status {$statusLabel})."
            );

            return $lockedUser->fresh() ?? $lockedUser;
        });

        return redirect()
            ->route('users.index')
            ->with('success', "Data pengguna \"{$updated->name}\" berhasil diperbarui.");
    }

    public function resetPassword(ResetUserPasswordRequest $request, User $user): RedirectResponse
    {
        $newPassword = (string) $request->validated('password');

        DB::transaction(function () use ($request, $user, $newPassword): void {
            $lockedUser = User::query()
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedUser->update([
                'password' => Hash::make($newPassword),
            ]);

            ActivityLogger::log(
                $request->user(),
                'user_password_reset',
                "Mereset password akun pengguna {$lockedUser->name} ({$lockedUser->username})."
            );
        });

        return redirect()
            ->route('users.edit', $user)
            ->with('success', "Password akun \"{$user->name}\" berhasil direset.");
    }

    private function safeQueryString(Request $request, string $key): string
    {
        $value = $request->query($key);

        if (! is_scalar($value)) {
            return '';
        }

        return trim((string) $value);
    }
}
