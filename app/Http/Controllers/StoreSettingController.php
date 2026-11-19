<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateStoreSettingRequest;
use App\Models\StoreSetting;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class StoreSettingController extends Controller
{
    public function index(): View
    {
        return view('settings.index', [
            'setting' => StoreSetting::current(),
        ]);
    }

    public function update(UpdateStoreSettingRequest $request): RedirectResponse
    {
        $setting = StoreSetting::current();
        $data = $request->validated();

        $oldLogo = $setting->logo;
        $oldQris = $setting->qris_image;

        $newLogoPath = null;
        $newQrisPath = null;

        try {
            $nextLogo = $this->resolveUploadedPath(
                $request->file('logo'),
                'store/logo',
                $oldLogo,
                $request->boolean('remove_logo'),
                $newLogoPath,
                'Gagal menyimpan logo toko.'
            );

            $nextQris = $this->resolveUploadedPath(
                $request->file('qris_image'),
                'store/qris',
                $oldQris,
                $request->boolean('remove_qris_image'),
                $newQrisPath,
                'Gagal menyimpan gambar QRIS.'
            );

            $updated = DB::transaction(function () use ($setting, $request, $data, $nextLogo, $nextQris): StoreSetting {
                $locked = StoreSetting::query()->whereKey($setting->id)->lockForUpdate()->firstOrFail();

                $address = isset($data['address']) && $data['address'] !== '' ? (string) $data['address'] : null;
                $phone = isset($data['phone']) && $data['phone'] !== '' ? (string) $data['phone'] : null;

                $locked->update([
                    'store_name' => (string) $data['store_name'],
                    'address' => $address,
                    'phone' => $phone,
                    'logo' => $nextLogo,
                    'qris_image' => $nextQris,
                    'receipt_title' => (string) $data['receipt_title'],
                    'receipt_footer' => (string) ($data['receipt_footer'] ?? ''),
                    'show_logo_on_receipt' => $request->has('show_logo_on_receipt')
                        ? $request->boolean('show_logo_on_receipt')
                        : (bool) $locked->show_logo_on_receipt,
                    'auto_print_receipt' => $request->has('auto_print_receipt')
                        ? $request->boolean('auto_print_receipt')
                        : (bool) $locked->auto_print_receipt,
                    'receipt_paper_size' => (string) $data['receipt_paper_size'],
                ]);

                ActivityLogger::log(
                    $request->user(),
                    'store_setting_updated',
                    "Memperbarui pengaturan toko {$locked->store_name} (kertas {$locked->receipt_paper_size})."
                );

                return $locked->fresh() ?? $locked;
            });
        } catch (Throwable $exception) {
            if ($newLogoPath !== null) {
                Storage::disk('public')->delete($newLogoPath);
            }
            if ($newQrisPath !== null) {
                Storage::disk('public')->delete($newQrisPath);
            }

            throw $exception;
        }

        if ($oldLogo && $oldLogo !== $updated->logo) {
            Storage::disk('public')->delete($oldLogo);
        }

        if ($oldQris && $oldQris !== $updated->qris_image) {
            Storage::disk('public')->delete($oldQris);
        }

        return redirect()
            ->route('settings.index')
            ->with('success', 'Pengaturan toko dan tampilan struk berhasil disimpan.');
    }

    private function resolveUploadedPath(
        ?UploadedFile $file,
        string $directory,
        ?string $existingPath,
        bool $shouldRemove,
        ?string &$newStoredPath,
        string $errorMessage
    ): ?string {
        if ($file !== null) {
            $putResult = Storage::disk('public')->putFile($directory, $file);
            if ($putResult === false) {
                throw new RuntimeException($errorMessage);
            }
            $newStoredPath = $putResult;

            return $putResult;
        }

        if ($shouldRemove) {
            return null;
        }

        return $existingPath;
    }
}
