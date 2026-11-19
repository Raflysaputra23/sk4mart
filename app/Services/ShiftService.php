<?php

namespace App\Services;

use App\Models\CashShift;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ShiftService
{
    private const MAX_CASH_VALUE = 9999999999.99;

    public function getActiveShift(User $user): ?CashShift
    {
        return CashShift::query()
            ->where('user_id', $user->id)
            ->where('status', 'open')
            ->first();
    }

    /**
     * Open a new cash shift for a user, enforcing PostgreSQL single-open-shift constraint.
     */
    public function open(User $user, float $openingCash, ?string $notes = null): CashShift
    {
        if (! is_finite($openingCash) || $openingCash < 0) {
            throw ValidationException::withMessages([
                'opening_cash' => 'Modal awal kas minimal Rp 0.',
            ]);
        }

        if ($openingCash > self::MAX_CASH_VALUE) {
            throw ValidationException::withMessages([
                'opening_cash' => 'Modal awal kas melebihi batas maksimum sistem.',
            ]);
        }

        $normalizedOpeningCash = round($openingCash, 2);
        $cleanNotes = $this->normalizeOptionalText($notes);

        try {
            return DB::transaction(function () use ($user, $normalizedOpeningCash, $cleanNotes): CashShift {
                if (CashShift::query()->where('user_id', $user->id)->where('status', 'open')->exists()) {
                    throw ValidationException::withMessages([
                        'opening_cash' => 'Anda masih memiliki shift kasir yang sedang aktif.',
                    ]);
                }

                $shift = CashShift::create([
                    'user_id' => $user->id,
                    'opening_cash' => $normalizedOpeningCash,
                    'opened_at' => now(),
                    'status' => 'open',
                    'notes' => $cleanNotes,
                ]);

                $noteSuffix = $cleanNotes !== null ? " Catatan: {$cleanNotes}." : '';

                ActivityLogger::log(
                    $user,
                    'shift_opened',
                    "Membuka shift kasir #{$shift->id} dengan modal awal {$this->formatRupiah($normalizedOpeningCash)}.{$noteSuffix}"
                );

                return $shift;
            });
        } catch (UniqueConstraintViolationException|QueryException $exception) {
            // PostgreSQL partial unique index cash_shifts_one_open_per_user prevents concurrent double-open races.
            if ($this->isUniqueViolation($exception)) {
                throw ValidationException::withMessages([
                    'opening_cash' => 'Anda masih memiliki shift kasir yang sedang aktif.',
                ]);
            }

            throw $exception;
        }
    }

    /**
     * Compute live cash, QRIS, expected drawer cash, and pending sales summary for a shift.
     *
     * @return array{
     *     opening_cash: float,
     *     cash_sales_total: float,
     *     qris_sales_total: float,
     *     expected_cash: float,
     *     pending_count: int,
     *     pending_sales: Collection<int, Sale>
     * }
     */
    public function summarize(CashShift $shift): array
    {
        $paidTotalsByMethod = Sale::query()
            ->where('sales.cash_shift_id', $shift->id)
            ->where('sales.status', 'completed')
            ->join('payments', 'payments.sale_id', '=', 'sales.id')
            ->where('payments.payment_status', 'paid')
            ->selectRaw('payments.method, COALESCE(SUM(sales.total_amount), 0) as total')
            ->groupBy('payments.method')
            ->pluck('total', 'payments.method');

        $openingCash = round((float) $shift->opening_cash, 2);
        $cashSalesTotal = round((float) ($paidTotalsByMethod['cash'] ?? 0), 2);
        $qrisSalesTotal = round((float) ($paidTotalsByMethod['qris'] ?? 0), 2);
        $expectedCash = round($openingCash + $cashSalesTotal, 2);

        $pendingSales = Sale::query()
            ->with(['payment', 'user'])
            ->where('cash_shift_id', $shift->id)
            ->where('status', 'pending')
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        return [
            'opening_cash' => $openingCash,
            'cash_sales_total' => $cashSalesTotal,
            'qris_sales_total' => $qrisSalesTotal,
            'expected_cash' => $expectedCash,
            'pending_count' => $pendingSales->count(),
            'pending_sales' => $pendingSales,
        ];
    }

    /**
     * Close an open shift, enforcing clean closing unless bulk pending cancellation is explicitly requested.
     */
    public function close(CashShift $shift, float $closingCash, ?string $notes, bool $cancelPending, User $actor): CashShift
    {
        if (! is_finite($closingCash) || $closingCash < 0) {
            throw ValidationException::withMessages([
                'closing_cash' => 'Kas fisik akhir tidak boleh bernilai negatif.',
            ]);
        }

        if ($closingCash > self::MAX_CASH_VALUE) {
            throw ValidationException::withMessages([
                'closing_cash' => 'Kas fisik akhir melebihi batas maksimum sistem.',
            ]);
        }

        $normalizedClosingCash = round($closingCash, 2);
        $cleanNotes = $this->normalizeOptionalText($notes);

        return DB::transaction(function () use ($shift, $normalizedClosingCash, $cleanNotes, $cancelPending, $actor): CashShift {
            $lockedShift = CashShift::query()
                ->whereKey($shift->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedShift->status !== 'open') {
                throw ValidationException::withMessages([
                    'shift' => 'Shift kasir ini sudah ditutup sebelumnya.',
                ]);
            }

            $pendingSales = Sale::query()
                ->where('cash_shift_id', $lockedShift->id)
                ->where('status', 'pending')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($pendingSales->isNotEmpty() && ! $cancelPending) {
                throw ValidationException::withMessages([
                    'pending_sales' => "Penutupan shift ditolak karena masih terdapat {$pendingSales->count()} transaksi pending yang harus diselesaikan atau dibatalkan.",
                ]);
            }

            $closedAt = now();

            if ($pendingSales->isNotEmpty() && $cancelPending) {
                $pendingSaleIds = $pendingSales->pluck('id')->all();
                $lockedPayments = Payment::query()
                    ->whereIn('sale_id', $pendingSaleIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('sale_id');

                foreach ($pendingSales as $pendingSale) {
                    $pendingSale->update([
                        'status' => 'cancelled',
                        'cancelled_by' => $actor->id,
                        'cancelled_at' => $closedAt,
                        'cancellation_reason' => 'Dibatalkan saat penutupan shift',
                    ]);

                    $payment = $lockedPayments->get($pendingSale->id);
                    if ($payment !== null) {
                        $payment->update([
                            'payment_status' => 'failed',
                        ]);
                    }

                    // Pending sales never deducted product stock, so stock and stock_movements remain untouched.
                    ActivityLogger::log(
                        $actor,
                        'sale_cancelled',
                        "Membatalkan transaksi pending {$pendingSale->invoice_number} saat penutupan shift #{$lockedShift->id}. Alasan: Dibatalkan saat penutupan shift."
                    );
                }
            }

            $cashSalesTotal = (float) Sale::query()
                ->where('sales.cash_shift_id', $lockedShift->id)
                ->where('sales.status', 'completed')
                ->join('payments', 'payments.sale_id', '=', 'sales.id')
                ->where('payments.method', 'cash')
                ->where('payments.payment_status', 'paid')
                ->sum('sales.total_amount');

            $openingCash = round((float) $lockedShift->opening_cash, 2);
            $expectedCash = round($openingCash + round($cashSalesTotal, 2), 2);
            $difference = round($normalizedClosingCash - $expectedCash, 2);
            $mergedNotes = $this->mergeShiftNotes($lockedShift->notes, $cleanNotes);

            $lockedShift->update([
                'closing_cash' => $normalizedClosingCash,
                'expected_cash' => $expectedCash,
                'difference' => $difference,
                'closed_at' => $closedAt,
                'status' => 'closed',
                'notes' => $mergedNotes,
            ]);

            ActivityLogger::log(
                $actor,
                'shift_closed',
                "Menutup shift kasir #{$lockedShift->id} dengan kas fisik {$this->formatRupiah($normalizedClosingCash)}, kas sistem {$this->formatRupiah($expectedCash)}, dan selisih {$this->formatSignedRupiah($difference)}."
            );

            return $lockedShift->fresh(['user']);
        });
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return $exception instanceof UniqueConstraintViolationException
            || (string) $exception->getCode() === '23505'
            || (string) ($exception->errorInfo[0] ?? '') === '23505';
    }

    private function normalizeOptionalText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function mergeShiftNotes(?string $existingNotes, ?string $closingNotes): ?string
    {
        $existing = $this->normalizeOptionalText($existingNotes);

        if ($closingNotes === null) {
            return $existing;
        }

        if ($existing === null) {
            return $closingNotes;
        }

        return "{$existing}\nCatatan tutup: {$closingNotes}";
    }

    private function formatRupiah(float $amount): string
    {
        $decimals = abs($amount - round($amount)) > 0.001 ? 2 : 0;

        return 'Rp '.number_format($amount, $decimals, ',', '.');
    }

    private function formatSignedRupiah(float $amount): string
    {
        if ($amount > 0) {
            return '+'.$this->formatRupiah($amount);
        }

        if ($amount < 0) {
            return '-'.$this->formatRupiah(abs($amount));
        }

        return 'Rp 0';
    }
}
