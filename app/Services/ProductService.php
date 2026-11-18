<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ProductService
{
    /**
     * Create a new product with an optional uploaded image.
     *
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
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk('public')->delete($storedPath);
            }

            throw $exception;
        }
    }

    /**
     * Update an existing product and optionally replace or remove its stored image.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Product $product, array $data, ?UploadedFile $image, bool $removeImage, User $actor): Product
    {
        $oldImage = $product->image;
        $newUploadedPath = null;
        $nextImage = $oldImage;

        if ($image !== null) {
            $putResult = Storage::disk('public')->putFile('products', $image);
            if ($putResult === false) {
                throw new RuntimeException('Gagal menyimpan gambar produk.');
            }
            $newUploadedPath = $putResult;
            $nextImage = $newUploadedPath;
        } elseif ($removeImage) {
            $nextImage = null;
        }

        try {
            $updated = DB::transaction(function () use ($product, $data, $nextImage, $actor): Product {
                $product->update([
                    'category_id' => array_key_exists('category_id', $data) ? (int) $data['category_id'] : $product->category_id,
                    'code' => array_key_exists('code', $data) ? trim((string) $data['code']) : $product->code,
                    'name' => array_key_exists('name', $data) ? trim((string) $data['name']) : $product->name,
                    'image' => $nextImage,
                    'purchase_price' => array_key_exists('purchase_price', $data) ? round((float) $data['purchase_price'], 2) : $product->purchase_price,
                    'selling_price' => array_key_exists('selling_price', $data) ? round((float) $data['selling_price'], 2) : $product->selling_price,
                    'stock' => array_key_exists('stock', $data) ? (int) $data['stock'] : $product->stock,
                    'min_stock' => array_key_exists('min_stock', $data) ? (int) $data['min_stock'] : $product->min_stock,
                    'unit' => array_key_exists('unit', $data) ? trim((string) $data['unit']) : $product->unit,
                    'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $product->is_active,
                ]);

                ActivityLogger::log(
                    $actor,
                    'product_updated',
                    "Memperbarui produk {$product->code} ({$product->name})."
                );

                return $product->fresh('category') ?? $product;
            });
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

    /**
     * Soft-deactivate a product referenced by sale items or stock movements, or delete it permanently if unused.
     */
    public function deleteOrDeactivate(Product $product, User $actor): string
    {
        $imageToDelete = null;

        $outcome = DB::transaction(function () use ($product, $actor, &$imageToDelete): string {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasHistory()) {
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
}
