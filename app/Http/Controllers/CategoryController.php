<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCategoryRequest;
use App\Http\Requests\UpdateCategoryRequest;
use App\Models\Category;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CategoryController extends Controller
{
    public function index(Request $request): View
    {
        $search = $this->safeQueryString($request, 'search');
        $escapedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);

        $categories = Category::query()
            ->withCount('products')
            ->when($search !== '', function ($query) use ($escapedSearch): void {
                $query->where('name', 'ilike', "%{$escapedSearch}%");
            })
            ->orderBy('name')
            ->paginate(15)
            ->appends(array_filter([
                'search' => $search !== '' ? $search : null,
            ], fn ($value): bool => $value !== null));

        return view('categories.index', [
            'categories' => $categories,
            'search' => $search,
            'totalCategories' => Category::query()->count(),
        ]);
    }

    public function store(StoreCategoryRequest $request): RedirectResponse
    {
        $category = DB::transaction(function () use ($request): Category {
            $created = Category::create($request->validated());

            ActivityLogger::log(
                $request->user(),
                'category_created',
                "Menambahkan kategori produk {$created->name}."
            );

            return $created;
        });

        return redirect()
            ->route('categories.index')
            ->with('success', "Kategori \"{$category->name}\" berhasil ditambahkan.");
    }

    public function update(UpdateCategoryRequest $request, Category $category): RedirectResponse
    {
        DB::transaction(function () use ($request, $category): void {
            $category->update($request->validated());

            ActivityLogger::log(
                $request->user(),
                'category_updated',
                "Memperbarui kategori produk {$category->name}."
            );
        });

        return redirect()
            ->route('categories.index')
            ->with('success', "Kategori \"{$category->name}\" berhasil diperbarui.");
    }

    public function destroy(Request $request, Category $category): RedirectResponse
    {
        if ($category->products()->exists()) {
            return redirect()
                ->route('categories.index')
                ->with('error', "Kategori \"{$category->name}\" tidak dapat dihapus karena masih memiliki produk.");
        }

        $categoryName = $category->name;

        DB::transaction(function () use ($request, $category, $categoryName): void {
            $category->delete();

            ActivityLogger::log(
                $request->user(),
                'category_deleted',
                "Menghapus kategori produk {$categoryName}."
            );
        });

        return redirect()
            ->route('categories.index')
            ->with('success', "Kategori \"{$categoryName}\" berhasil dihapus.");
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
