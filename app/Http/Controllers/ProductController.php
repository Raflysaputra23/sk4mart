<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();

        $search = $this->safeQueryString($request, 'search');
        if ($search === '') {
            $search = $this->safeQueryString($request, 'q');
        }
        $escapedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);

        $categoryIdRaw = $this->safeQueryString($request, 'category_id');
        $categoryId = ctype_digit($categoryIdRaw) && (int) $categoryIdRaw > 0 && (int) $categoryIdRaw <= 2147483647
            ? (int) $categoryIdRaw
            : null;

        $stockStatusRaw = $this->safeQueryString($request, 'stock_status');
        $stockStatus = in_array($stockStatusRaw, ['low', 'out'], true) ? $stockStatusRaw : '';

        $statusRaw = $this->safeQueryString($request, 'status');
        $status = $isAdmin
            ? (in_array($statusRaw, ['all', 'active', 'inactive'], true) ? $statusRaw : 'all')
            : 'active';

        $productsQuery = Product::query()
            ->with('category')
            ->when($isAdmin, fn ($query) => $query->withExists(['saleItems', 'stockMovements']))
            ->when(! $isAdmin || $status === 'active', fn ($query) => $query->active())
            ->when($isAdmin && $status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($search !== '', function ($query) use ($escapedSearch): void {
                $query->where(function ($subQuery) use ($escapedSearch): void {
                    $subQuery->where('name', 'ilike', "%{$escapedSearch}%")
                        ->orWhere('code', 'ilike', "%{$escapedSearch}%");
                });
            })
            ->when($categoryId !== null, fn ($query) => $query->where('category_id', $categoryId))
            ->when($stockStatus === 'low', fn ($query) => $query->active()->whereColumn('stock', '<=', 'min_stock'))
            ->when($stockStatus === 'out', fn ($query) => $query->where('stock', 0))
            ->orderByDesc('is_active')
            ->orderBy('name');

        $products = $productsQuery->paginate(12)->appends(array_filter([
            'search' => $search !== '' ? $search : null,
            'category_id' => $categoryId !== null ? (string) $categoryId : null,
            'stock_status' => $stockStatus !== '' ? $stockStatus : null,
            'status' => $isAdmin && $status !== 'all' ? $status : null,
        ], fn ($value): bool => $value !== null));

        $categories = Category::query()->orderBy('name')->get();

        $activeCount = Product::query()->active()->count();
        $lowStockCount = Product::query()->active()->whereColumn('stock', '<=', 'min_stock')->count();
        $inactiveCount = $isAdmin ? Product::query()->where('is_active', false)->count() : 0;

        return view('products.index', [
            'products' => $products,
            'categories' => $categories,
            'isAdmin' => $isAdmin,
            'filters' => [
                'search' => $search,
                'category_id' => $categoryId !== null ? (string) $categoryId : '',
                'stock_status' => $stockStatus,
                'status' => $status,
            ],
            'stats' => [
                'active' => $activeCount,
                'low_stock' => $lowStockCount,
                'inactive' => $inactiveCount,
            ],
        ]);
    }

    public function create(): View
    {
        return view('products.create', [
            'categories' => Category::query()->orderBy('name')->get(),
        ]);
    }

    public function store(StoreProductRequest $request, ProductService $productService): RedirectResponse
    {
        $data = $request->validated();
        $data['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : true;

        $product = $productService->create($data, $request->file('image'), $request->user());

        return redirect()
            ->route('products.index')
            ->with('success', "Produk \"{$product->name}\" berhasil ditambahkan.");
    }

    public function edit(Product $product): View
    {
        return view('products.edit', [
            'product' => $product->load('category'),
            'categories' => Category::query()->orderBy('name')->get(),
            'hasHistory' => $product->hasHistory(),
        ]);
    }

    public function update(UpdateProductRequest $request, Product $product, ProductService $productService): RedirectResponse
    {
        $data = $request->validated();

        if ($request->has('is_active')) {
            $data['is_active'] = $request->boolean('is_active');
        } else {
            unset($data['is_active']);
        }

        $updated = $productService->update(
            $product,
            $data,
            $request->file('image'),
            $request->boolean('remove_image'),
            $request->user()
        );

        return redirect()
            ->route('products.index')
            ->with('success', "Produk \"{$updated->name}\" berhasil diperbarui.");
    }

    public function destroy(Request $request, Product $product, ProductService $productService): RedirectResponse
    {
        $productName = $product->name;
        $outcome = $productService->deleteOrDeactivate($product, $request->user());

        $message = $outcome === 'deactivated'
            ? "Produk \"{$productName}\" memiliki riwayat transaksi atau stok sehingga dinonaktifkan dan disembunyikan dari katalog POS."
            : "Produk \"{$productName}\" berhasil dihapus permanen.";

        return redirect()
            ->route('products.index')
            ->with('success', $message);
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
