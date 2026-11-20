<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use RuntimeException;
use Shuchkin\SimpleXLSXGen;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportExportService
{
    /**
     * Generate and return a PDF report download using barryvdh/laravel-dompdf.
     *
     * @param  array<string, mixed>  $reportData
     */
    public function downloadPdf(array $reportData): Response
    {
        $filename = $this->buildFilename($reportData, 'pdf');

        $pdf = Pdf::loadView('reports.pdf', [
            'report' => $reportData,
            'generatedAt' => now(),
        ])->setPaper('a4', 'portrait');

        return $pdf->download($filename);
    }

    /**
     * Generate and return an .xlsx report download using shuchkin/simplexlsxgen.
     *
     * @param  array<string, mixed>  $reportData
     */
    public function downloadExcel(array $reportData): BinaryFileResponse
    {
        $filename = $this->buildFilename($reportData, 'xlsx');

        $storeName = (string) ($reportData['store_setting']->store_name ?? 'SK4MART');
        $filters = $reportData['filters'];
        $stockSummary = $reportData['stock_summary'];
        $pendingSummary = $reportData['pending_summary'];
        $cancelledSummary = $reportData['cancelled_summary'];

        $summaryRows = [
            ['<b>Laporan Penjualan dan Persediaan SK4MART</b>', ''],
            ['Toko', $this->safeCellText($storeName)],
            ['Periode', $this->safeCellText((string) $filters['period_label'])],
            ['Filter Kasir', $this->safeCellText((string) $filters['cashier_name'])],
            ['Filter Metode', $this->safeCellText((string) $filters['method_label'])],
            ['Dicetak Pada', now()->format('d/m/Y H:i:s')],
            ['', ''],
            ['<b>Metrik Penjualan (Transaksi Lunas berdasarkan payments.paid_at)</b>', '<b>Nilai</b>'],
            ['Total Omzet Lunas (Rp)', (float) $reportData['total_revenue']],
            ['Jumlah Transaksi Lunas', (int) $reportData['completed_count']],
            ['Rata-rata Transaksi (Rp)', (float) $reportData['average_transaction']],
            ['Omzet Tunai Lunas (Rp)', (float) $reportData['cash_revenue']],
            ['Jumlah Transaksi Tunai', (int) $reportData['cash_count']],
            ['Omzet QRIS Lunas (Rp)', (float) $reportData['qris_revenue']],
            ['Jumlah Transaksi QRIS', (int) $reportData['qris_count']],
            ['Estimasi Laba Kotor (Rp)', (float) $reportData['gross_profit_estimate']],
            ['', ''],
            ['<b>Transaksi Non-Lunas (Terpisah dari Omzet Bersih)</b>', '<b>Nilai</b>'],
            ['Transaksi Pending (Jumlah)', (int) $pendingSummary['count']],
            ['Transaksi Pending (Total Rp)', (float) $pendingSummary['total_amount']],
            ['Transaksi Dibatalkan (Jumlah)', (int) $cancelledSummary['count']],
            ['Transaksi Dibatalkan (Total Rp)', (float) $cancelledSummary['total_amount']],
            ['', ''],
            ['<b>Ringkasan Persediaan Saat Ini</b>', '<b>Nilai</b>'],
            ['Produk Aktif', (int) $stockSummary['active_count']],
            ['Produk Stok Aman', (int) $stockSummary['healthy_stock_count']],
            ['Produk Stok Menipis', (int) $stockSummary['low_stock_count']],
            ['Produk Stok Habis', (int) $stockSummary['out_of_stock_count']],
            ['Valuasi Stok Modal (Rp)', (float) $stockSummary['inventory_valuation']],
            ['Valuasi Stok Harga Jual (Rp)', (float) $stockSummary['retail_valuation']],
        ];

        $transactionRows = [
            [
                '<b>No. Invoice</b>',
                '<b>Waktu Lunas</b>',
                '<b>Waktu Buat</b>',
                '<b>Kasir</b>',
                '<b>Metode</b>',
                '<b>No. Referensi</b>',
                '<b>Total Item</b>',
                '<b>Total (Rp)</b>',
            ],
        ];

        foreach ($reportData['transactions'] as $sale) {
            $methodLabel = match ($sale->payment?->method) {
                'cash' => 'Tunai',
                'qris' => 'QRIS',
                default => '-',
            };

            $transactionRows[] = [
                $this->safeCellText((string) $sale->invoice_number),
                $sale->payment?->paid_at?->format('Y-m-d H:i:s') ?? '-',
                $sale->transaction_date?->format('Y-m-d H:i:s') ?? '-',
                $this->safeCellText((string) ($sale->user?->name ?? 'Pengguna')),
                $methodLabel,
                $this->safeCellText((string) ($sale->payment?->reference_number ?? '-')),
                (int) $sale->items->sum('quantity'),
                round((float) $sale->total_amount, 2),
            ];
        }

        $topProductRows = [
            [
                '<b>Kode</b>',
                '<b>Nama Produk</b>',
                '<b>Satuan</b>',
                '<b>Qty Terjual</b>',
                '<b>Omzet (Rp)</b>',
                '<b>Estimasi Laba Kotor (Rp)</b>',
            ],
        ];

        foreach ($reportData['top_products'] as $productRow) {
            $topProductRows[] = [
                $this->safeCellText((string) $productRow['product_code']),
                $this->safeCellText((string) $productRow['product_name']),
                $this->safeCellText((string) $productRow['unit']),
                (int) $productRow['total_quantity'],
                (float) $productRow['total_revenue'],
                (float) $productRow['gross_profit_estimate'],
            ];
        }

        $lowStockRows = [
            [
                '<b>Kode</b>',
                '<b>Nama Produk</b>',
                '<b>Kategori</b>',
                '<b>Stok Saat Ini</b>',
                '<b>Stok Minimum</b>',
                '<b>Satuan</b>',
                '<b>Status</b>',
            ],
        ];

        foreach ($stockSummary['low_stock_items'] as $item) {
            $lowStockRows[] = [
                $this->safeCellText((string) $item->code),
                $this->safeCellText((string) $item->name),
                $this->safeCellText((string) ($item->category?->name ?? 'Tanpa Kategori')),
                (int) $item->stock,
                (int) $item->min_stock,
                $this->safeCellText((string) $item->unit),
                (int) $item->stock === 0 ? 'Stok Habis' : 'Stok Menipis',
            ];
        }

        $xlsx = SimpleXLSXGen::fromArray($summaryRows, 'Ringkasan')
            ->addSheet($transactionRows, 'Transaksi Lunas')
            ->addSheet($topProductRows, 'Produk Terlaris')
            ->addSheet($lowStockRows, 'Stok Menipis');

        $tmpPath = tempnam(sys_get_temp_dir(), 'kamart_rep_');
        if ($tmpPath === false) {
            throw new RuntimeException('Gagal membuat berkas sementara untuk ekspor Excel.');
        }

        if (! $xlsx->saveAs($tmpPath)) {
            @unlink($tmpPath);
            throw new RuntimeException('Gagal menulis berkas laporan Excel (.xlsx).');
        }

        return response()->download($tmpPath, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /**
     * @param  array<string, mixed>  $reportData
     */
    private function buildFilename(array $reportData, string $extension): string
    {
        $start = (string) ($reportData['filters']['start_date'] ?? now()->format('Y-m-d'));
        $end = (string) ($reportData['filters']['end_date'] ?? now()->format('Y-m-d'));

        return "laporan-sk4mart-{$start}-sd-{$end}.{$extension}";
    }

    private function safeCellText(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        if (preg_match('/^[=+\-@]/', $trimmed) === 1) {
            return SimpleXLSXGen::raw("'".$trimmed);
        }

        return SimpleXLSXGen::raw($trimmed);
    }
}
