<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ProductService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?UploadedFile $image, User $actor): Product
    {
        $storedPath = null;

        if ($image !== null) {
            $putResult = Storage::disk('public')->putFile('products', $image);
            if ($putResult === false) {
                throw new RuntimeException('Gagal menyimpan gambar produk.');
            }
            $storedPath = $putResult;
        }

        try {
            return DB::transaction(function () use ($data, $storedPath, $actor): Product {
                $product = Product::create([
                    'category_id' => (int) $data['category_id'],
                    'code' => trim((string) $data['code']),
                    'name' => trim((string) $data['name']),
                    'image' => $storedPath,
                    'purchase_price' => round((float) $data['purchase_price'], 2),
                    'selling_price' => round((float) $data['selling_price'], 2),
                    'stock' => (int) ($data['stock'] ?? 0),
                    'min_stock' => (int) ($data['min_stock'] ?? 0),
                    'unit' => trim((string) ($data['unit'] ?? 'pcs')),
                    'is_active' => (bool) ($data['is_active'] ?? true),
                ]);

                ActivityLogger::log(
                    $actor,
                    'product_created',
                    "Menambahkan produk {$product->code} ({$product->name})."
                );

                return $product->fresh('category') ?? $product;
            });
        } catch (QueryException $exception) {
            if ($storedPath !== null) {
                Storage::disk('public')->delete($storedPath);
            }

            $this->rethrowConstraintAsValidation($exception);
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk('public')->delete($storedPath);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Product $product, array $data, ?UploadedFile $image, bool $removeImage, User $actor): Product
    {
        $newUploadedPath = null;

        if ($image !== null) {
            $putResult = Storage::disk('public')->putFile('products', $image);
            if ($putResult === false) {
                throw new RuntimeException('Gagal menyimpan gambar produk.');
            }
            $newUploadedPath = $putResult;
        }

        $oldImage = null;
        $nextImage = null;

        try {
            $updated = DB::transaction(function () use ($product, $data, $newUploadedPath, $removeImage, $actor, &$oldImage, &$nextImage): Product {
                $locked = Product::query()
                    ->whereKey($product->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $oldImage = $locked->image;
                $nextImage = $newUploadedPath !== null
                    ? $newUploadedPath
                    : ($removeImage ? null : $oldImage);

                $stockBefore = (int) $locked->stock;
                $stockAfter = array_key_exists('stock', $data) ? (int) $data['stock'] : $stockBefore;

                $locked->update([
                    'category_id' => array_key_exists('category_id', $data) ? (int) $data['category_id'] : $locked->category_id,
                    'code' => array_key_exists('code', $data) ? trim((string) $data['code']) : $locked->code,
                    'name' => array_key_exists('name', $data) ? trim((string) $data['name']) : $locked->name,
                    'image' => $nextImage,
                    'purchase_price' => array_key_exists('purchase_price', $data) ? round((float) $data['purchase_price'], 2) : $locked->purchase_price,
                    'selling_price' => array_key_exists('selling_price', $data) ? round((float) $data['selling_price'], 2) : $locked->selling_price,
                    'stock' => $stockAfter,
                    'min_stock' => array_key_exists('min_stock', $data) ? (int) $data['min_stock'] : $locked->min_stock,
                    'unit' => array_key_exists('unit', $data) ? trim((string) $data['unit']) : $locked->unit,
                    'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $locked->is_active,
                ]);

                if ($stockAfter !== $stockBefore) {
                    StockMovement::create([
                        'product_id' => $locked->id,
                        'user_id' => $actor->id,
                        'type' => 'adjustment',
                        'quantity' => abs($stockAfter - $stockBefore),
                        'stock_before' => $stockBefore,
                        'stock_after' => $stockAfter,
                        'reference_type' => 'manual',
                        'reference_id' => null,
                        'reason' => 'Perubahan stok melalui edit produk',
                        'description' => "Edit produk {$locked->code}",
                    ]);
                }

                ActivityLogger::log(
                    $actor,
                    'product_updated',
                    "Memperbarui produk {$locked->code} ({$locked->name})."
                );

                return $locked->fresh('category') ?? $locked;
            });
        } catch (QueryException $exception) {
            if ($newUploadedPath !== null) {
                Storage::disk('public')->delete($newUploadedPath);
            }

            $this->rethrowConstraintAsValidation($exception);
        } catch (Throwable $exception) {
            if ($newUploadedPath !== null) {
                Storage::disk('public')->delete($newUploadedPath);
            }

            throw $exception;
        }

        if ($oldImage && $oldImage !== $nextImage) {
            Storage::disk('public')->delete($oldImage);
        }

        return $updated;
    }

    public function deleteOrDeactivate(Product $product, User $actor): string
    {
        $imageToDelete = null;

        $outcome = DB::transaction(function () use ($product, $actor, &$imageToDelete): string {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasHistory()) {
                if (! $locked->is_active) {
                    return 'deactivated';
                }

                $locked->update(['is_active' => false]);

                ActivityLogger::log(
                    $actor,
                    'product_deactivated',
                    "Menonaktifkan produk {$locked->code} ({$locked->name}) karena memiliki riwayat transaksi atau stok."
                );

                return 'deactivated';
            }

            $code = $locked->code;
            $name = $locked->name;
            $imageToDelete = $locked->image;

            $locked->delete();

            ActivityLogger::log(
                $actor,
                'product_deleted',
                "Menghapus produk {$code} ({$name})."
            );

            return 'deleted';
        });

        if ($outcome === 'deleted' && $imageToDelete) {
            Storage::disk('public')->delete($imageToDelete);
        }

        return $outcome;
    }

    /**
     * @return never
     */
    private function rethrowConstraintAsValidation(QueryException $exception): void
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        if ($exception instanceof UniqueConstraintViolationException || $sqlState === '23505') {
            throw ValidationException::withMessages([
                'code' => 'Kode produk sudah digunakan oleh produk lain.',
            ]);
        }

        if ($sqlState === '23503') {
            throw ValidationException::withMessages([
                'category_id' => 'Kategori produk yang dipilih tidak ditemukan.',
            ]);
        }

        throw $exception;
    }
}
