@props([
    'product' => null,
    'categories',
    'action',
    'method' => 'POST',
    'submitLabel' => 'Simpan Produk',
])

@php
    $isEdit = $product !== null;
    $existingImageUrl = $product?->imageUrl();
    $safeOld = static function (string $key, mixed $default = ''): string {
        $val = old($key, $default);

        return is_scalar($val) ? (string) $val : (string) $default;
    };
@endphp

@if ($categories->isEmpty())
    <div role="alert" class="mb-5 rounded-xl border border-amber-300 bg-[#FEF3C7] px-4 py-3 text-sm font-medium text-[#92400E]">
        Belum ada kategori produk. Silakan
        <a href="{{ route('categories.index') }}" class="underline font-semibold text-[#005BA6]">buat kategori terlebih dahulu</a>
        sebelum menambahkan produk.
    </div>
@endif

@if ($errors->any())
    <div role="alert" class="mb-5 rounded-xl border border-red-300 bg-[#FEE2E2] px-4 py-3 text-sm font-medium text-[#991B1B]">
        {{ $errors->first() }}
    </div>
@endif

<form
    method="POST"
    action="{{ $action }}"
    enctype="multipart/form-data"
    class="space-y-6"
    x-data="{
        submitting: false,
        previewUrl: null,
        removeExisting: {{ $safeOld('remove_image', '0') === '1' ? 'true' : 'false' }},
        handleFileChange(event) {
            const file = event.target.files?.[0];
            if (this.previewUrl) {
                URL.revokeObjectURL(this.previewUrl);
                this.previewUrl = null;
            }
            if (file) {
                this.previewUrl = URL.createObjectURL(file);
                this.removeExisting = false;
            }
        },
        clearSelectedFile() {
            if (this.previewUrl) {
                URL.revokeObjectURL(this.previewUrl);
                this.previewUrl = null;
            }
            if (this.$refs.imageInput) {
                this.$refs.imageInput.value = '';
            }
        }
    }"
    @submit="submitting = true"
>
    @csrf
    @if ($method !== 'POST')
        @method($method)
    @endif

    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
        <div>
            <label for="product-code" class="block text-sm font-semibold text-slate-900 mb-1.5">
                Kode Produk / SKU
            </label>
            <input
                id="product-code"
                name="code"
                type="text"
                maxlength="30"
                required
                value="{{ $safeOld('code', $product?->code ?? '') }}"
                placeholder="Contoh: MNM-003"
                @error('code')
                    aria-invalid="true"
                    aria-describedby="product-code-error"
                @enderror
                class="w-full min-h-11 px-3.5 py-2.5 rounded-lg border text-sm text-slate-900 placeholder:text-slate-500 bg-white {{ $errors->has('code') ? 'border-red-600' : 'border-slate-300' }}"
            >
            @error('code')
                <p id="product-code-error" class="mt-1.5 text-xs font-medium text-[#991B1B]">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="product-category" class="block text-sm font-semibold text-slate-900 mb-1.5">
                Kategori Produk
            </label>
            <select
                id="product-category"
                name="category_id"
                required
                @error('category_id')
                    aria-invalid="true"
                    aria-describedby="product-category-error"
                @enderror
                class="w-full min-h-11 px-3.5 py-2.5 rounded-lg border text-sm text-slate-900 bg-white {{ $errors->has('category_id') ? 'border-red-600' : 'border-slate-300' }}"
            >
                <option value="">Pilih kategori</option>
                @foreach ($categories as $category)
                    <option
                        value="{{ $category->id }}"
                        {{ $safeOld('category_id', $product?->category_id ?? '') === (string) $category->id ? 'selected' : '' }}
                    >
                        {{ $category->name }}
                    </option>
                @endforeach
            </select>
            @error('category_id')
                <p id="product-category-error" class="mt-1.5 text-xs font-medium text-[#991B1B]">{{ $message }}</p>
            @enderror
        </div>

        <div class="md:col-span-2">
            <label for="product-name" class="block text-sm font-semibold text-slate-900 mb-1.5">
                Nama Produk
            </label>
            <input
                id="product-name"
                name="name"
                type="text"
                maxlength="150"
                required
                value="{{ $safeOld('name', $product?->name ?? '') }}"
                placeholder="Contoh: Teh Hijau Botol 350ml"
                @error('name')
                    aria-invalid="true"
                    aria-describedby="product-name-error"
                @enderror
                class="w-full min-h-11 px-3.5 py-2.5 rounded-lg border text-sm text-slate-900 placeholder:text-slate-500 bg-white {{ $errors->has('name') ? 'border-red-600' : 'border-slate-300' }}"
            >
            @error('name')
                <p id="product-name-error" class="mt-1.5 text-xs font-medium text-[#991B1B]">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="product-purchase-price" class="block text-sm font-semibold text-slate-900 mb-1.5">
                Harga Beli (Rp)
            </label>
            <input
                id="product-purchase-price"
                name="purchase_price"
                type="number"
                step="0.01"
                min="0"
                required
                value="{{ $safeOld('purchase_price', $product ? (float) $product->purchase_price : '') }}"
                placeholder="0"
                @error('purchase_price')
                    aria-invalid="true"
                    aria-describedby="product-purchase-price-error"
                @enderror
                class="w-full min-h-11 px-3.5 py-2.5 rounded-lg border text-sm text-slate-900 placeholder:text-slate-500 bg-white {{ $errors->has('purchase_price') ? 'border-red-600' : 'border-slate-300' }}"
            >
            @error('purchase_price')
                <p id="product-purchase-price-error" class="mt-1.5 text-xs font-medium text-[#991B1B]">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="product-selling-price" class="block text-sm font-semibold text-slate-900 mb-1.5">
                Harga Jual (Rp)
            </label>
            <input
                id="product-selling-price"
                name="selling_price"
                type="number"
                step="0.01"
                min="0"
                required
                value="{{ $safeOld('selling_price', $product ? (float) $product->selling_price : '') }}"
                placeholder="0"
                @error('selling_price')
                    aria-invalid="true"
                    aria-describedby="product-selling-price-error"
                @enderror
                class="w-full min-h-11 px-3.5 py-2.5 rounded-lg border text-sm text-slate-900 placeholder:text-slate-500 bg-white {{ $errors->has('selling_price') ? 'border-red-600' : 'border-slate-300' }}"
            >
            @error('selling_price')
                <p id="product-selling-price-error" class="mt-1.5 text-xs font-medium text-[#991B1B]">{{ $message }}</p>
            @enderror
        </div>

        <div>
            @if ($isEdit)
                <p class="block text-sm font-semibold text-slate-900 mb-1.5">
                    Stok Saat Ini
                </p>
                <div class="w-full min-h-11 px-3.5 py-2.5 rounded-lg border border-slate-200 bg-slate-50 text-sm font-semibold text-slate-900 flex items-center justify-between gap-2">
                    <span>{{ $product->stock }} {{ $product->unit }}</span>
                    <a
                        href="{{ route('stock.index', ['tab' => 'adjustment']) }}"
                        class="text-xs font-semibold text-[#005BA6] hover:underline shrink-0"
                    >
                        Sesuaikan di Manajemen Stok
                    </a>
                </div>
                <p class="mt-1 text-xs text-slate-600">
                    Perubahan stok dilakukan melalui menu Manajemen Stok agar setiap mutasi tercatat di riwayat stok.
                </p>
            @else
                <label for="product-stock" class="block text-sm font-semibold text-slate-900 mb-1.5">
                    Stok Awal
                </label>
                <input
                    id="product-stock"
                    name="stock"
                    type="number"
                    step="1"
                    min="0"
                    required
                    value="{{ $safeOld('stock', 0) }}"
                    @error('stock')
                        aria-invalid="true"
                        aria-describedby="product-stock-error"
                    @enderror
                    class="w-full min-h-11 px-3.5 py-2.5 rounded-lg border text-sm text-slate-900 bg-white {{ $errors->has('stock') ? 'border-red-600' : 'border-slate-300' }}"
                >
                @error('stock')
                    <p id="product-stock-error" class="mt-1.5 text-xs font-medium text-[#991B1B]">{{ $message }}</p>
                @enderror
            @endif
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label for="product-min-stock" class="block text-sm font-semibold text-slate-900 mb-1.5">
                    Batas Stok Minimum
                </label>
                <input
                    id="product-min-stock"
                    name="min_stock"
                    type="number"
                    step="1"
                    min="0"
                    required
                    value="{{ $safeOld('min_stock', $product?->min_stock ?? 5) }}"
                    @error('min_stock')
                        aria-invalid="true"
                        aria-describedby="product-min-stock-error"
                    @enderror
                    class="w-full min-h-11 px-3.5 py-2.5 rounded-lg border text-sm text-slate-900 bg-white {{ $errors->has('min_stock') ? 'border-red-600' : 'border-slate-300' }}"
                >
                @error('min_stock')
                    <p id="product-min-stock-error" class="mt-1.5 text-xs font-medium text-[#991B1B]">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="product-unit" class="block text-sm font-semibold text-slate-900 mb-1.5">
                    Satuan
                </label>
                <input
                    id="product-unit"
                    name="unit"
                    type="text"
                    maxlength="20"
                    required
                    value="{{ $safeOld('unit', $product?->unit ?? 'pcs') }}"
                    placeholder="pcs / botol / kotak"
                    @error('unit')
                        aria-invalid="true"
                        aria-describedby="product-unit-error"
                    @enderror
                    class="w-full min-h-11 px-3.5 py-2.5 rounded-lg border text-sm text-slate-900 placeholder:text-slate-500 bg-white {{ $errors->has('unit') ? 'border-red-600' : 'border-slate-300' }}"
                >
                @error('unit')
                    <p id="product-unit-error" class="mt-1.5 text-xs font-medium text-[#991B1B]">{{ $message }}</p>
                @enderror
            </div>
        </div>
    </div>

    {{-- Upload foto produk --}}
    <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 sm:p-5 space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-start gap-4">
            <div class="shrink-0">
                <template x-if="previewUrl">
                    <img
                        :src="previewUrl"
                        alt="Pratinjau gambar produk baru"
                        width="96"
                        height="96"
                        class="w-24 h-24 rounded-xl object-cover border border-slate-200 bg-white"
                    >
                </template>

                <template x-if="!previewUrl">
                    <div>
                        @if ($isEdit && $existingImageUrl)
                            <div x-show="!removeExisting">
                                <img
                                    src="{{ $existingImageUrl }}"
                                    alt="{{ $product->name }}"
                                    width="96"
                                    height="96"
                                    class="w-24 h-24 rounded-xl object-cover border border-slate-200 bg-white"
                                >
                            </div>
                            <div x-show="removeExisting" x-cloak class="w-24 h-24 rounded-xl border border-dashed border-slate-300 bg-white flex items-center justify-center text-center p-2 text-xs font-medium text-slate-600">
                                Gambar akan dihapus
                            </div>
                        @elseif ($isEdit)
                            <x-product-thumbnail :product="$product" size="lg" />
                        @else
                            <div class="w-24 h-24 rounded-xl border border-dashed border-slate-300 bg-white flex items-center justify-center text-center p-2 text-xs font-medium text-slate-600">
                                Tanpa Foto
                            </div>
                        @endif
                    </div>
                </template>
            </div>

            <div class="flex-1 min-w-0 space-y-2">
                <label for="product-image" class="block text-sm font-semibold text-slate-900">
                    Foto Produk <span class="font-normal text-slate-600">(opsional)</span>
                </label>
                <p class="text-xs text-slate-600">
                    Format yang didukung: JPG, JPEG, PNG, atau WEBP dengan ukuran maksimal 2 MB. Jika dikosongkan, sistem menampilkan ikon inisial kategori.
                </p>

                <div class="flex flex-wrap items-center gap-2 pt-1">
                    <input
                        id="product-image"
                        x-ref="imageInput"
                        name="image"
                        type="file"
                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                        @change="handleFileChange($event)"
                        @error('image')
                            aria-invalid="true"
                            aria-describedby="product-image-error"
                        @enderror
                        class="block w-full sm:w-auto text-sm text-slate-700 file:mr-3 file:min-h-11 file:px-4 file:py-2 file:rounded-lg file:border file:border-slate-300 file:bg-white file:text-slate-900 file:text-xs file:font-semibold hover:file:bg-slate-50"
                    >
                    <button
                        type="button"
                        x-show="previewUrl"
                        x-cloak
                        @click="clearSelectedFile()"
                        class="inline-flex items-center justify-center min-h-11 px-3 py-2 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 text-xs font-semibold"
                    >
                        Batalkan Pilihan
                    </button>
                </div>

                @error('image')
                    <p id="product-image-error" class="text-xs font-medium text-[#991B1B]">{{ $message }}</p>
                @enderror

                @if ($isEdit && $existingImageUrl)
                    <div class="pt-1">
                        <label class="inline-flex items-center gap-2.5 min-h-11 text-sm font-medium text-[#991B1B]">
                            <input
                                type="checkbox"
                                name="remove_image"
                                value="1"
                                x-model="removeExisting"
                                @change="if (removeExisting) clearSelectedFile()"
                                class="w-4 h-4 rounded border-slate-300 text-[#DC2626]"
                            >
                            <span>Hapus gambar produk saat ini</span>
                        </label>
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- Toggle status aktif --}}
    <div class="pt-1">
        <input type="hidden" name="is_active" value="0">
        <label class="inline-flex items-center gap-2.5 min-h-11 text-sm font-medium text-slate-800">
            <input
                type="checkbox"
                name="is_active"
                value="1"
                {{ filter_var($safeOld('is_active', ($product?->is_active ?? true) ? '1' : '0'), FILTER_VALIDATE_BOOLEAN) ? 'checked' : '' }}
                class="w-4 h-4 rounded border-slate-300 text-[#0072CE]"
            >
            <span>Produk aktif dan ditampilkan di katalog POS</span>
        </label>
    </div>

    <div class="pt-4 border-t border-slate-200 flex flex-wrap items-center justify-end gap-3">
        <a
            href="{{ route('products.index') }}"
            class="inline-flex items-center justify-center min-h-11 px-4 py-2.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 text-sm font-semibold transition-colors"
        >
            Batal
        </a>
        <button
            type="submit"
            :disabled="submitting"
            class="inline-flex items-center justify-center min-h-11 px-5 py-2.5 rounded-lg bg-[#0072CE] hover:bg-[#005BA6] disabled:opacity-60 text-white text-sm font-semibold transition-colors"
        >
            <span x-text="submitting ? 'Menyimpan...' : @js($submitLabel)">{{ $submitLabel }}</span>
        </button>
    </div>
</form>
