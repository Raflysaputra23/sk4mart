# Kamart (Business Center POS) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build Kamart (Business Center POS), an installable PWA and responsive web POS + inventory system for one retail location with two-stage pending-to-paid atomic checkout, cash shifts, multi-mode thermal receipt printing, and PDF/Excel reporting.

**Architecture:** Laravel 12 monolith running on PHP 8.5 backed by PostgreSQL with ACID transactions and row-level locking (`SELECT ... FOR UPDATE`). Server-rendered Blade views styled with Tailwind CSS (`Clean Retail Light`, primary `#0072CE`) are paired with Alpine.js for the reactive POS cart, payment modal, and live receipt preview, plus a modular `ThermalPrinter` JavaScript ESC/POS bridge (WebUSB/Web Serial, Web Bluetooth BLE + RawBT Android Intent, and CSS Thermal `window.print()`) and Service Worker PWA assets.

**Tech Stack:** PHP 8.5, Laravel 12, PostgreSQL, Blade, Tailwind CSS, Alpine.js, Vite, `barryvdh/laravel-dompdf`, `openspout/openspout`, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-11-19-kamart-pos-design.md`

---

## Global Constraints

- **Runtime & Database**: PHP 8.5, Laravel 12, PostgreSQL (no MySQL); use PostgreSQL `CHECK` constraints for fixed value domains and `lockForUpdate()` (`SELECT ... FOR UPDATE`) for concurrency-safe stock mutations and invoice sequencing.
- **Styling & Theme**: Tailwind CSS only (no Bootstrap); `Clean Retail Light` (`#F8FAFC` page background, `#FFFFFF` surfaces, `#0F172A` primary text, `#475569` secondary text, `#0072CE` primary accent, `#16A34A` paid/safe, `#D97706` pending/low-stock, `#DC2626` cancelled/error).
- **Copy & Typography Rules**: Indonesian UI copy across all screens, labels, validation errors, and receipts; zero em dash characters anywhere in UI copy or docs.
- **Roles & Access**: Two roles (`admin`, `kasir`) checked in backend middleware and policies (`BR-10`); Admin has full access including `/pos`; Kasir accesses `/dashboard`, `/pos`, `/products` (active read-only), `/transactions` (own only), and `/shifts` (own only).
- **Security & Integrity**: Server recalculates all prices and totals (`BR-12`); stock never drops below zero (`BR-04`); stock reduces only on payment confirmation (`BR-05`), never on `pending` checkout (`TC-09`); CSRF protection and password hashing on all internal routes (`BR-01`).
- **Platform & Quality Gate**: Responsive across desktop, laptop, and mobile (`>= 44px` tap targets, zero horizontal overflow); installable PWA on `localhost` (`manifest.webmanifest`, `sw.js`, `/offline.html`); run `antislop` audit in **AFTER** mode once implementation completes.

## Review Focus

1. **Concurrent `pending` confirmations racing for the last remaining stock (`TC-16`)**: Two cashiers confirm separate `pending` sales referencing the last unit(s) of the same product; PostgreSQL `ORDER BY id FOR UPDATE` locking must allow the first to succeed and reject the second cleanly without negative stock -> pinned in Task 6 (`test_second_payment_confirmation_for_last_stock_is_rejected_and_stock_never_goes_negative`).
2. **Product edited while a `pending` sale awaits payment (`BR-12`)**: Admin changes a product's name or `selling_price` after Cashier created a `pending` sale; confirming payment later must preserve the snapshot `product_name`, `price`, and `subtotal` captured at checkout -> pinned in Task 6 (`test_pending_sale_retains_snapshot_price_and_name_when_product_is_updated_before_payment`).
3. **Deactivating or demoting the last active Admin (`FR-09`)**: Admin tries to toggle `is_active = false` or change `role` to `kasir` on the sole remaining active Admin; backend must reject the request and leave the account active -> pinned in Task 8 (`test_last_active_admin_cannot_be_deactivated_or_demoted`).
4. **Deleting a product with sales or stock history (`FR-03`)**: Admin submits delete on a product referenced by `sale_items` or `stock_movements`; controller/service must block permanent deletion and instead soft-deactivate (`is_active = false`) while keeping historical references intact -> pinned in Task 3 (`test_product_with_history_is_soft_deactivated_and_hidden_from_pos_catalog`).
5. **Cancelling a `completed` cash sale from an already-`closed` shift (`TC-12`)**: Admin cancels a cash sale whose shift is `closed`; stock must restore exactly once, `sales.status` becomes `cancelled`, `payments.payment_status` becomes `refunded`, and the closed shift's historical `expected_cash` and `difference` remain immutable -> pinned in Task 6 (`test_cancelling_completed_cash_sale_from_closed_shift_restores_stock_once_without_mutating_closed_shift`).

---

## File Structure

- **Core Config & Migrations**: `.env`, `.env.testing`, `phpunit.xml`, `database/migrations/2026_11_19_000001..000010_*.php`, `database/seeders/DatabaseSeeder.php`
- **Models**: `app/Models/{User,Category,Product,CashShift,Sale,SaleItem,Payment,StockMovement,ActivityLog,StoreSetting}.php`
- **Services**:
  - `app/Services/ActivityLogger.php` (centralized audit logging)
  - `app/Services/ProductService.php` (product CRUD, optional image storage/cleanup, soft-deactivation)
  - `app/Services/StockService.php` (stock in/out/adjustment with atomic row lock and movement logs)
  - `app/Services/ShiftService.php` (open shift, summary calculation, hard-blocked clean close, bulk-cancel-pending-and-close)
  - `app/Services/SaleService.php` (pending checkout, atomic payment confirmation with ordered row lock, pending/completed cancellations)
  - `app/Services/ReportService.php` & `app/Services/ReportExportService.php` (`paid_at`-based analytics, PDF & `.xlsx` export)
- **Middleware & Policies**: `app/Http/Middleware/EnsureRole.php`, `app/Policies/{SalePolicy,CashShiftPolicy}.php`
- **Controllers & Requests**:
  - `app/Http/Controllers/{AuthController,DashboardController,CategoryController,ProductController,StockController,ShiftController,PosController,TransactionController,ReportController,UserController,ActivityLogController,StoreSettingController}.php`
  - `app/Http/Requests/*` (dedicated FormRequests for auth, products, categories, stock movements, shifts, checkout, confirm payment, cancellations, users, store settings)
- **Frontend & PWA**:
  - `resources/css/app.css` (Tailwind v4 theme + `@media print` 58mm/80mm thermal CSS)
  - `resources/js/{app.js,thermal-printer.js,pos-terminal.js,pwa.js}`
  - `resources/views/layouts/{app.blade.php,guest.blade.php,print.blade.php}`
  - `resources/views/{auth,dashboard,pos,products,categories,stock,shifts,transactions,reports,users,activity-logs,settings}/...`
  - `public/{manifest.webmanifest,sw.js,offline.html}` and `public/icons/{icon-192.png,icon-512.png}`
- **Tests**: `tests/Feature/{AuthAndRoleTest,CatalogAndProductTest,StockManagementTest,CashShiftTest,PosCheckoutAndCancellationTest,StoreSettingsAndReceiptTest,ReportAndUserManagementTest,PwaAndResponsiveTest}.php`

---

### Task 1: Laravel 12 Scaffold, PostgreSQL 10-Table Schema, Models, Seeders, and ActivityLogger

**Files:**
- Create: `composer.json`, `package.json`, `.env`, `.env.testing`, `phpunit.xml`
- Create: `database/migrations/2026_11_19_000001_update_users_table_for_kamart.php`
- Create: `database/migrations/2026_11_19_000002_create_categories_table.php`
- Create: `database/migrations/2026_11_19_000003_create_products_table.php`
- Create: `database/migrations/2026_11_19_000004_create_cash_shifts_table.php`
- Create: `database/migrations/2026_11_19_000005_create_sales_table.php`
- Create: `database/migrations/2026_11_19_000006_create_sale_items_table.php`
- Create: `database/migrations/2026_11_19_000007_create_payments_table.php`
- Create: `database/migrations/2026_11_19_000008_create_stock_movements_table.php`
- Create: `database/migrations/2026_11_19_000009_create_activity_logs_table.php`
- Create: `database/migrations/2026_11_19_000010_create_store_settings_table.php`
- Create: `app/Models/{User,Category,Product,CashShift,Sale,SaleItem,Payment,StockMovement,ActivityLog,StoreSetting}.php`
- Create: `app/Services/ActivityLogger.php`
- Create: `database/seeders/DatabaseSeeder.php`
- Test: `tests/Feature/SchemaAndSeederTest.php`

**Interfaces:**
- Produces:
  - Eloquent Models with typed casts/relations: `User` (`isAdmin(): bool`, `isKasir(): bool`), `Category`, `Product` (`isLowStock(): bool`, `imageUrl(): ?string`), `CashShift`, `Sale` (`items()`, `payment()`, `user()`, `cashShift()`, `cancelledByUser()`), `SaleItem`, `Payment`, `StockMovement`, `ActivityLog`, `StoreSetting` (`current(): self`).
  - `ActivityLogger::log(User $user, string $activity, string $description, ?string $ipAddress = null): ActivityLog`

- [ ] **Step 1: Scaffold Laravel 12 into `D:\MyWorkspace\kamart` without overwriting `PRD_Business_Center_POS.docx` or `docs/`**
  Initialize git (`git init`), install Laravel 12 via Composer in a temp subfolder and merge into `D:\MyWorkspace\kamart`, install npm deps (`tailwindcss`, `@tailwindcss/vite`, `alpinejs`, `chart.js`), install `barryvdh/laravel-dompdf` and `openspout/openspout` (verify PHP 8.5 composer compatibility), and configure `.env` + `.env.testing` + `phpunit.xml` to use PostgreSQL (`kamart` and `kamart_test` databases; create both databases in local PostgreSQL and run `php artisan storage:link`).
- [ ] **Step 2: Write the failing schema & seeder test in `tests/Feature/SchemaAndSeederTest.php`**

```php
public function test_postgresql_schema_constraints_and_default_seeders_work(): void
{
    $this->seed();
    $this->assertDatabaseHas('users', ['username' => 'admin', 'role' => 'admin', 'is_active' => true]);
    $this->assertDatabaseHas('users', ['username' => 'kasir', 'role' => 'kasir', 'is_active' => true]);
    $this->assertDatabaseHas('store_settings', ['store_name' => 'Kamart', 'receipt_paper_size' => '58mm']);

    $this->expectException(\Illuminate\Database\QueryException::class);
    \App\Models\Product::create([
        'category_id' => \App\Models\Category::first()->id,
        'code' => 'NEG-01',
        'name' => 'Test Negative',
        'purchase_price' => 1000,
        'selling_price' => 2000,
        'stock' => -1,
        'min_stock' => 1,
        'unit' => 'pcs',
    ]);
}
```

- [ ] **Step 3: Run test to verify it fails**
  Run: `php artisan test tests/Feature/SchemaAndSeederTest.php`
  Expected: FAIL (migrations and models do not exist yet).
- [ ] **Step 4: Write all 10 PostgreSQL migrations, 10 Eloquent models, `ActivityLogger`, and `DatabaseSeeder`**
  - Ensure `cash_shifts` includes a PostgreSQL partial unique index (`CREATE UNIQUE INDEX cash_shifts_one_open_per_user ON cash_shifts (user_id) WHERE status = 'open'`).
  - Ensure `products` includes `image` (nullable), `CHECK (stock >= 0)`, `CHECK (purchase_price >= 0)`, `CHECK (selling_price >= 0)`.
  - Ensure `sales` includes `status IN ('pending','completed','cancelled')`, `cancelled_by`, `cancelled_at`, `cancellation_reason`, and composite index `(status, transaction_date)`.
  - Ensure `payments` includes `sale_id` unique FK, `method IN ('cash','qris')`, `payment_status IN ('pending','paid','failed','refunded')`, `paid_at`.
  - Ensure `store_settings` includes `store_name` (default `'Kamart'`), `receipt_title` (`'KAMART - BUSINESS CENTER'`), `receipt_footer` (`'Terima kasih telah berbelanja di Kamart.'`), `show_logo_on_receipt`, `auto_print_receipt`, `receipt_paper_size IN ('58mm','80mm')`.
  - Seed default `admin` and `kasir` accounts (with password `'password'`), starter retail categories (`Makanan`, `Minuman`, `Alat Tulis`), starter sample products, and singleton `store_settings`.
- [ ] **Step 5: Run migrations and `SchemaAndSeederTest` to verify it passes**
  Run: `php artisan migrate:fresh --seed && php artisan test tests/Feature/SchemaAndSeederTest.php`
  Expected: PASS.
- [ ] **Step 6: Commit**
  Commit scaffold, PostgreSQL migrations, models, `ActivityLogger`, and seeders.

---

### Task 2: Authentication (`FR-01`), Role Middleware (`BR-10`), Responsive App Shell (`#0072CE`), and PWA Assets

**Files:**
- Create: `app/Http/Controllers/AuthController.php`
- Create: `app/Http/Requests/LoginRequest.php`
- Create: `app/Http/Middleware/EnsureRole.php`
- Modify: `bootstrap/app.php` (register `role` middleware alias and guest redirect to `/login`)
- Create: `resources/css/app.css`
- Create: `resources/js/app.js`, `resources/js/pwa.js`
- Create: `resources/views/layouts/app.blade.php`, `resources/views/layouts/guest.blade.php`
- Create: `resources/views/components/kamart-logo.blade.php`, `resources/views/components/printer-status-badge.blade.php`
- Create: `resources/views/auth/login.blade.php`
- Create: `public/manifest.webmanifest`, `public/sw.js`, `public/offline.html`, `public/icons/icon-192.png`, `public/icons/icon-512.png`
- Modify: `routes/web.php`
- Test: `tests/Feature/AuthAndRoleTest.php`, `tests/Feature/PwaAndResponsiveTest.php`

**Interfaces:**
- Consumes: `User`, `StoreSetting::current()`, `ActivityLogger::log()`
- Produces:
  - Middleware alias `role:admin` / `role:admin,kasir` (`EnsureRole::handle(Request $request, Closure $next, string ...$roles): Response`)
  - Blade layouts `<x-layouts.app :title="$title">` (desktop collapsible sidebar + mobile drawer + topbar with printer status slot, shift badge, PWA install button, user menu) and `<x-layouts.guest>`

- [ ] **Step 1: Write failing tests for auth, active-account guard, role boundaries (`TC-01`, `TC-02`, `TC-03`), and PWA manifest/SW**

```php
// AuthAndRoleTest.php
public function test_valid_admin_and_kasir_can_login_and_inactive_or_wrong_password_is_rejected(): void { /* TC-01, TC-02, inactive user check */ }
public function test_kasir_is_forbidden_from_admin_routes_with_403(): void { /* TC-03, TC-15 checks /products/create, /stock, /reports, /users, /settings, /activity-logs */ }
public function test_guest_is_redirected_to_login_from_internal_pages(): void { /* BR-01 */ }

// PwaAndResponsiveTest.php
public function test_pwa_manifest_service_worker_and_offline_page_are_served(): void { /* Assert 200 & JSON keys name=Kamart, theme_color=#0072CE, display=standalone; sw.js & offline.html 200 */ }
```

- [ ] **Step 2: Run tests to verify they fail**
  Run: `php artisan test tests/Feature/AuthAndRoleTest.php tests/Feature/PwaAndResponsiveTest.php`
  Expected: FAIL (routes and controllers not defined).
- [ ] **Step 3: Implement `AuthController`, `EnsureRole`, Clean Retail Light layout shell (`#0072CE`), Kamart SVG logo component, and PWA assets**
  - `AuthController`: login via `username` + `password`, check `is_active === true` (if false, reject with `"Akun Anda tidak aktif. Hubungi Admin."`), regenerate session, redirect to `/dashboard`, log login/logout in `activity_logs`.
  - Generate real `192x192` and `512x512` PNG icons (using GD/PHP script during build) featuring the Kamart `#0072CE` mark, wire `manifest.webmanifest`, `sw.js` (Cache-First for `/build/assets/*` and `/icons/*`, Network-First for HTML routes with `/offline.html` fallback, never caching non-GET or `/pos/*`), and `beforeinstallprompt` install button in `resources/js/pwa.js`.
  - Build desktop collapsible sidebar (`>= 1024px`) + mobile slide-over drawer (`< 1024px`, `Escape` closable, `>= 44px` tap targets) in `resources/views/layouts/app.blade.php`.
- [ ] **Step 4: Run tests to verify they pass**
  Run: `php artisan test tests/Feature/AuthAndRoleTest.php tests/Feature/PwaAndResponsiveTest.php`
  Expected: PASS.
- [ ] **Step 5: Commit**

---

### Task 3: Category & Product Catalog with Optional Image Upload and Soft-Deactivation (`FR-03`)

**Files:**
- Create: `app/Services/ProductService.php`
- Create: `app/Http/Controllers/{CategoryController,ProductController}.php`
- Create: `app/Http/Requests/{StoreCategoryRequest,UpdateCategoryRequest,StoreProductRequest,UpdateProductRequest}.php`
- Create: `resources/views/categories/index.blade.php`
- Create: `resources/views/products/{index,create,edit}.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/CatalogAndProductTest.php`

**Interfaces:**
- Consumes: `Category`, `Product`, `ActivityLogger::log()`
- Produces:
  - `ProductService::create(array $data, ?UploadedFile $image, User $actor): Product`
  - `ProductService::update(Product $product, array $data, ?UploadedFile $image, bool $removeImage, User $actor): Product`
  - `ProductService::deleteOrDeactivate(Product $product, User $actor): string` (returns `'deleted'` or `'deactivated'`)

- [ ] **Step 1: Write failing tests covering `TC-04`, optional image upload/removal, category delete protection, Kasir read-only product view, and Review Focus #4 (`test_product_with_history_is_soft_deactivated_and_hidden_from_pos_catalog`)**

```php
public function test_admin_can_create_product_with_and_without_optional_image_and_unique_code_is_enforced(): void { /* TC-04 + Storage::fake('public') */ }
public function test_admin_can_remove_existing_product_image_on_update(): void { /* Upload then remove_image=1 asserts image is null & old file deleted */ }
public function test_category_with_products_cannot_be_deleted(): void { /* Returns validation/error flash and preserves category */ }
public function test_kasir_sees_only_active_products_and_cannot_mutate_products_or_categories(): void { /* Kasir gets 200 on /products seeing active only, 403 on POST/PUT/DELETE */ }
public function test_product_with_history_is_soft_deactivated_and_hidden_from_pos_catalog(): void { /* Review Focus #4: product referenced by sale_item or stock_movement sets is_active=false instead of deleting */ }
```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/CatalogAndProductTest.php`
  Expected: FAIL.
- [ ] **Step 3: Implement `ProductService`, controllers, FormRequests, and responsive Blade views**
  - Validate optional `image`: `nullable|image|mimes:jpg,jpeg,png,webp|max:2048`; store under `storage/app/public/products`; delete superseded file on replace or `remove_image=1`.
  - Render clean category-initials/retail-icon SVG placeholder wherever `product->image` is null.
  - Enforce unique `code`, non-negative prices/stock/min_stock (`BR-02`, `BR-03`, `BR-04`), and soft-deactivation when `saleItems()->exists()` or `stockMovements()->exists()`.
- [ ] **Step 4: Run test to verify it passes**
  Run: `php artisan test tests/Feature/CatalogAndProductTest.php`
  Expected: PASS.
- [ ] **Step 5: Commit**

---

### Task 4: Manual Stock In, Stock Out, Stock Adjustment, and Low-Stock Alerts (`FR-06`)

**Files:**
- Create: `app/Services/StockService.php`
- Create: `app/Http/Controllers/StockController.php`
- Create: `app/Http/Requests/{StockInRequest,StockOutRequest,StockAdjustmentRequest}.php`
- Create: `resources/views/stock/index.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/StockManagementTest.php`

**Interfaces:**
- Consumes: `Product`, `StockMovement`, `ActivityLogger::log()`
- Produces:
  - `StockService::recordIn(Product $product, int $quantity, ?string $description, User $actor): StockMovement`
  - `StockService::recordOut(Product $product, int $quantity, string $reason, ?string $description, User $actor): StockMovement`
  - `StockService::recordAdjustment(Product $product, int $actualStock, string $reason, ?string $description, User $actor): StockMovement`

- [ ] **Step 1: Write failing tests covering `TC-10`, `TC-11`, `TC-13`, `BR-07`, and negative stock rejection**

```php
public function test_admin_can_record_stock_in_and_movement_history_stores_before_and_after(): void { /* TC-10 */ }
public function test_admin_stock_out_requires_reason_and_rejects_amount_exceeding_stock(): void { /* TC-11, BR-04, BR-07 */ }
public function test_admin_can_adjust_stock_to_actual_count_with_mandatory_reason(): void { /* FR-06 */ }
public function test_low_stock_alert_flags_active_products_at_or_below_min_stock(): void { /* TC-13 */ }
```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/StockManagementTest.php`
  Expected: FAIL.
- [ ] **Step 3: Implement `StockService` (wrapped in `DB::transaction()` + `lockForUpdate()`), `StockController`, requests, and `/stock` tabbed view**
  - Tabs for **Barang Masuk**, **Barang Keluar**, **Penyesuaian Stok**, and **Riwayat Pergerakan Stok** (`stock_movements` filterable by product/type/date) + **Stok Menipis** banner (`stock <= min_stock`).
- [ ] **Step 4: Run test to verify it passes**
  Run: `php artisan test tests/Feature/StockManagementTest.php`
  Expected: PASS.
- [ ] **Step 5: Commit**

---

### Task 5: Cash Shifts (`FR-10`) and Hard-Blocked Clean Shift Closing Policy

**Files:**
- Create: `app/Services/ShiftService.php`
- Create: `app/Policies/CashShiftPolicy.php`
- Create: `app/Http/Controllers/ShiftController.php`
- Create: `app/Http/Requests/{OpenShiftRequest,CloseShiftRequest}.php`
- Create: `resources/views/shifts/index.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/CashShiftTest.php`

**Interfaces:**
- Consumes: `CashShift`, `Sale`, `Payment`, `ActivityLogger::log()`
- Produces:
  - `ShiftService::getActiveShift(User $user): ?CashShift`
  - `ShiftService::open(User $user, float $openingCash, ?string $notes = null): CashShift`
  - `ShiftService::summarize(CashShift $shift): array` (`['opening_cash', 'cash_sales_total', 'qris_sales_total', 'expected_cash', 'pending_count', 'pending_sales']`)
  - `ShiftService::close(CashShift $shift, float $closingCash, ?string $notes, bool $cancelPending, User $actor): CashShift`

- [ ] **Step 1: Write failing tests for opening shift (including Rp 0 and duplicate-open prevention), `expected_cash` / `difference` math, hard-blocked closing while `pending` sales exist, and `cancel_pending = true` clean-close**

```php
public function test_user_can_open_shift_and_cannot_open_second_concurrent_shift(): void {}
public function test_closing_shift_is_hard_blocked_when_pending_sales_exist(): void { /* Expect validation/domain error and shift stays open */ }
public function test_cancel_all_pending_and_close_shift_cancels_pending_sales_without_touching_stock_and_calculates_expected_cash(): void {}
public function test_kasir_can_only_view_and_close_own_shifts_while_admin_sees_all(): void {}
```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/CashShiftTest.php`
  Expected: FAIL.
- [ ] **Step 3: Implement `ShiftService`, `CashShiftPolicy`, `ShiftController`, requests, and `/shifts` view**
  - Enforce hard block when `pending` sales exist and `$cancelPending === false`.
  - When `$cancelPending === true`, cancel all `pending` sales in that shift inside `DB::transaction()` (`status = 'cancelled'`, `payment_status = 'failed'`, `cancellation_reason = 'Dibatalkan saat penutupan shift'`), compute `expected_cash = opening_cash + SUM(total_amount of completed cash paid sales on shift)`, `difference = closing_cash - expected_cash`, mark `closed`, and log via `ActivityLogger`.
- [ ] **Step 4: Run test to verify it passes**
  Run: `php artisan test tests/Feature/CashShiftTest.php`
  Expected: PASS.
- [ ] **Step 5: Commit**

---

### Task 6: Two-Stage POS Checkout (`Pending` -> `Paid`), Atomic Stock Deduction (`TC-16`), and Sale Cancellation (`TC-12`)

**Files:**
- Create: `app/Services/SaleService.php`
- Create: `app/Policies/SalePolicy.php`
- Create: `app/Http/Controllers/{PosController,TransactionController}.php`
- Create: `app/Http/Requests/{CheckoutRequest,ConfirmPaymentRequest,CancelSaleRequest}.php`
- Create: `resources/views/pos/index.blade.php`
- Create: `resources/views/transactions/{index,show}.blade.php`
- Create: `resources/js/pos-terminal.js`
- Modify: `routes/web.php`, `resources/js/app.js`
- Test: `tests/Feature/PosCheckoutAndCancellationTest.php`

**Interfaces:**
- Consumes: `Product`, `CashShift`, `Sale`, `SaleItem`, `Payment`, `StockMovement`, `ShiftService`, `StoreSetting::current()`, `ActivityLogger::log()`
- Produces:
  - `SaleService::createPendingCheckout(User $cashier, CashShift $shift, array $items, string $preferredMethod): Sale`
  - `SaleService::confirmPayment(Sale $sale, string $method, float $amountPaid, ?string $referenceNumber, User $actor): Sale`
  - `SaleService::cancelPending(Sale $sale, string $reason, User $actor): Sale`
  - `SaleService::cancelCompleted(Sale $sale, string $reason, User $admin): Sale`
  - JSON endpoints: `POST /pos/checkout`, `POST /pos/sales/{sale}/confirm-payment`, `POST /pos/sales/{sale}/cancel-pending`, `GET /pos/pending`, `GET /pos/products`

- [ ] **Step 1: Write failing tests covering `TC-05` to `TC-09`, `TC-12`, `TC-16`, Admin cross-user pending confirmation, and Review Focus #1, #2, and #5**

```php
public function test_checkout_creates_pending_sale_without_reducing_stock(): void { /* TC-09, BR-05 */ }
public function test_cash_payment_rejects_insufficient_cash_and_completes_with_change_when_sufficient(): void { /* TC-05, TC-07, TC-08 */ }
public function test_qris_confirmation_deducts_stock_atomically_and_allows_admin_cross_user_confirmation(): void { /* TC-05 + Admin confirms Kasir pending sale */ }
public function test_checkout_or_confirmation_exceeding_stock_is_rejected(): void { /* TC-06 */ }
public function test_second_payment_confirmation_for_last_stock_is_rejected_and_stock_never_goes_negative(): void { /* Review Focus #1 / TC-16 */ }
public function test_pending_sale_retains_snapshot_price_and_name_when_product_is_updated_before_payment(): void { /* Review Focus #2 / BR-12 */ }
public function test_cancelling_completed_cash_sale_from_closed_shift_restores_stock_once_without_mutating_closed_shift(): void { /* Review Focus #5 / TC-12 + second cancel blocked (BR-11) */ }
public function test_kasir_cannot_cancel_completed_sale_or_view_other_kasirs_transactions(): void { /* FR-07 */ }
```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/PosCheckoutAndCancellationTest.php`
  Expected: FAIL.
- [ ] **Step 3: Implement `SaleService`, `SalePolicy`, `PosController`, `TransactionController`, requests, `pos-terminal.js`, and responsive POS + Transaction views**
  - Invoice number generator: `INV-YYYYMMDD-XXXX` generated safely under transaction lock / sequence retry so concurrent checkouts never collide.
  - In `SaleService::confirmPayment()`: lock `sales` row (`lockForUpdate()`), require `status === 'pending'`, load `saleItems` ordered by `product_id`, lock `products` rows (`orderBy('id')->lockForUpdate()`), re-verify active + `stock >= quantity`, decrement stock, insert `stock_movements` (`type = 'sale'`), update `payments` (`paid_at = now()`, `payment_status = 'paid'`) and `sales` (`status = 'completed'`), log activity.
  - Responsive POS UI (`resources/views/pos/index.blade.php` + `pos-terminal.js`):
    - Desktop `>= 1024px`: 2-column split-screen (search/category/product cards with optional image or placeholder left + sticky cart & Pending queue right).
    - Mobile `< 1024px`: full catalog + sticky bottom summary bar opening a slide-up cart drawer.
    - Enforces open shift modal if user has no `open` shift; opens Payment Modal immediately on **Bayar** showing QRIS image or Cash tendered/change calculator + option to hold in Antrean Pending or confirm paid.
- [ ] **Step 4: Run test to verify it passes**
  Run: `php artisan test tests/Feature/PosCheckoutAndCancellationTest.php`
  Expected: PASS.
- [ ] **Step 5: Commit**

---

### Task 7: Store Settings, Custom Receipt Live Preview, and Multi-Mode Thermal Printer Bridge

**Files:**
- Create: `app/Http/Controllers/StoreSettingController.php`
- Create: `app/Http/Requests/UpdateStoreSettingRequest.php`
- Create: `app/Http/Controllers/ReceiptController.php`
- Create: `resources/js/thermal-printer.js`
- Create: `resources/views/settings/index.blade.php`
- Create: `resources/views/layouts/print.blade.php`, `resources/views/transactions/receipt-print.blade.php`
- Modify: `resources/css/app.css` (`@media print` thermal `58mm` and `80mm` styles), `resources/js/app.js`, `resources/js/pos-terminal.js`, `resources/views/layouts/app.blade.php`, `resources/views/transactions/show.blade.php`, `routes/web.php`
- Test: `tests/Feature/StoreSettingsAndReceiptTest.php`

**Interfaces:**
- Consumes: `StoreSetting`, `Sale`, `ActivityLogger::log()`
- Produces:
  - `GET /transactions/{sale}/receipt-data` returning structured receipt JSON (store settings, custom title/footer/logo flag/paper size/auto-print flag, invoice, timestamps, cashier, items, payment breakdown)
  - `GET /transactions/{sale}/print` returning thermal CSS printable view (`58mm`/`80mm`)
  - Window/Alpine helper `window.KamartPrinter` (`thermal-printer.js`):
    - `connectWebUsb(): Promise<void>`, `connectWebSerial(): Promise<void>`, `connectWebBluetooth(): Promise<void>`, `setMode(mode: 'usb'|'serial'|'bluetooth'|'rawbt'|'system'): void`, `disconnect(): Promise<void>`, `testPrint(): Promise<void>`, `printReceipt(receiptPayload): Promise<{ printed: boolean, mode: string, reason?: string }>`

- [ ] **Step 1: Write failing tests for Store Settings updates (logo, QRIS image, custom receipt title/footer, `show_logo_on_receipt`, `auto_print_receipt`, `receipt_paper_size`) and receipt JSON/print endpoints**

```php
public function test_admin_can_update_store_settings_qris_logo_and_receipt_customization(): void {}
public function test_kasir_cannot_access_store_settings_but_can_fetch_receipt_data_for_own_paid_sale(): void {}
public function test_receipt_print_view_applies_58mm_or_80mm_paper_size_and_custom_header_footer(): void {}
```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/StoreSettingsAndReceiptTest.php`
  Expected: FAIL.
- [ ] **Step 3: Implement `StoreSettingController`, `ReceiptController`, `/settings` view with live receipt preview, and `thermal-printer.js`**
  - Implement clean ESC/POS byte encoder in `thermal-printer.js` (line wrapping for 32 cols `58mm` vs 48 cols `80mm`, bold/centered title, optional raster monochrome logo conversion via `<canvas>` when `show_logo_on_receipt` is true, aligned item/amount rows, custom footer, feed + partial cut).
  - Support all 3 connection modes simultaneously:
    1. WebUSB (`navigator.usb`) & Web Serial (`navigator.serial`) with auto-reconnect on permitted devices and `disconnect` event listener.
    2. Web Bluetooth (`navigator.bluetooth` BLE GATT serial services with chunked writes + `gattserverdisconnected` listener) AND **RawBT Android Intent (`rawbt:base64,...`)** option for Bluetooth Classic SPP printers on Android.
    3. **System Print Dialog (`window.print()`)** via hidden thermal iframe / `/transactions/{sale}/print` styled with CSS `58mm`/`80mm`.
  - Wire auto-print in `pos-terminal.js` upon `confirmPayment` success when `auto_print_receipt === true`; if hardware printer isn't connected and neither RawBT nor System Print was chosen as active mode, surface clear modal/toast offering **Hubungkan Printer**, **Cetak via Dialog Sistem**, or **Tutup**.
- [ ] **Step 4: Run test to verify it passes**
  Run: `php artisan test tests/Feature/StoreSettingsAndReceiptTest.php`
  Expected: PASS.
- [ ] **Step 5: Commit**

---

### Task 8: Role Dashboards (`FR-02`), Sales & Inventory Reports (`FR-08`) with PDF/Excel Export, User Management (`FR-09`), and Activity Logs

**Files:**
- Create: `app/Services/{ReportService,ReportExportService}.php`
- Create: `app/Http/Controllers/{DashboardController,ReportController,UserController,ActivityLogController}.php`
- Create: `app/Http/Requests/{StoreUserRequest,UpdateUserRequest,ResetUserPasswordRequest}.php`
- Create: `resources/views/dashboard/{admin,kasir}.blade.php`
- Create: `resources/views/reports/{index,pdf}.blade.php`
- Create: `resources/views/users/{index,create,edit}.blade.php`
- Create: `resources/views/activity-logs/index.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/ReportAndUserManagementTest.php`

**Interfaces:**
- Consumes: `User`, `Product`, `Sale`, `SaleItem`, `Payment`, `StockMovement`, `CashShift`, `ActivityLog`, `StoreSetting::current()`, `ActivityLogger::log()`
- Produces:
  - `ReportService::build(array $filters): array` (filters `period`, `start_date`, `end_date`, `user_id`, `method`; groups completed sales by `payments.paid_at`, computes net revenue, transaction count, gross profit estimate, cash vs QRIS breakdown, top products, stock summary, and separate counts/totals for pending & cancelled)
  - `ReportExportService::downloadPdf(array $reportData): Response`
  - `ReportExportService::downloadExcel(array $reportData): BinaryFileResponse`

- [ ] **Step 1: Write failing tests covering Admin vs Kasir dashboards (`FR-02`), `FR-08` report filters (`paid_at` attribution), PDF & Excel export responses, User CRUD + password reset (`FR-09`), Activity Logs, and Review Focus #3 (`test_last_active_admin_cannot_be_deactivated_or_demoted`)**

```php
public function test_admin_and_kasir_see_role_appropriate_dashboards_with_real_metrics(): void { /* FR-02 */ }
public function test_admin_reports_filter_completed_sales_by_paid_at_kasir_and_method(): void { /* TC-14 + paid_at vs pending transaction_date check */ }
public function test_admin_can_export_report_to_pdf_and_xlsx(): void { /* Assert 200 and application/pdf & spreadsheetml content-type */ }
public function test_admin_can_create_kasir_toggle_active_and_reset_password(): void { /* FR-09 */ }
public function test_last_active_admin_cannot_be_deactivated_or_demoted(): void { /* Review Focus #3 */ }
public function test_activity_logs_page_shows_recorded_user_actions_for_admin_only(): void {}
```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/ReportAndUserManagementTest.php`
  Expected: FAIL.
- [ ] **Step 3: Implement `DashboardController`, `ReportService`, `ReportExportService`, `ReportController`, `UserController`, `ActivityLogController`, requests, and Blade views**
  - Dashboards display strictly real PostgreSQL query values (zero fabricated numbers; Admin dashboard includes Chart.js 7/30-day revenue trend, low-stock table, top products, latest transactions; Kasir dashboard includes quick POS CTA, active shift badge, today's personal sales summary, recent personal transactions).
  - Build `.xlsx` export via `openspout/openspout` (multiple sheets or structured summary + transaction & top-product sections) and PDF via `barryvdh/laravel-dompdf` (`resources/views/reports/pdf.blade.php`), plus `@media print` browser report layout.
  - Guard against deactivating or changing the role of the last active Admin inside `UserController`.
- [ ] **Step 4: Run entire test suite + frontend build + final antislop AFTER audit**
  - Run: `php artisan test` (confirm all feature/unit tests pass against PostgreSQL `kamart_test`).
  - Run: `npm run build` (confirm Vite + Tailwind CSS v4 builds with zero errors).
  - Perform the user-requested **antislop AFTER mode** audit across built Blade views (checking contrast, empty/loading/error states, keyboard/focus states, `>= 44px` mobile touch targets, zero em dashes, zero dead controls) and log any findings in `anti-slop/audit-001-2026-11-19.md` for user number selection before patching.
- [ ] **Step 5: Commit**

---

## Self-Review Summary
- **Spec Coverage**: Every table (`users`, `categories`, `products` + optional `image`, `cash_shifts`, `sales`, `sale_items`, `payments`, `stock_movements`, `activity_logs`, `store_settings`), flow (open/clean-close shifts, pending checkout, atomic cash/QRIS confirmation, pending & closed-shift cancellations, manual stock in/out/adj, PDF/Excel reports, multi-mode thermal printer bridge, PWA), rule (`BR-01`..`BR-13`), and acceptance case (`TC-01`..`TC-16`) maps directly to Tasks 1 through 8.
- **Type & Signature Consistency**: Verified `ActivityLogger::log`, `ProductService`, `StockService`, `ShiftService`, `SaleService`, `ReportService`, `ReportExportService`, and `window.KamartPrinter` match across `Consumes`/`Produces` blocks.
- **Review Focus Pinned**: All 5 high-risk failure modes have named, concrete tests in Tasks 3, 6, and 8.
