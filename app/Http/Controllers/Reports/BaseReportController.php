<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

abstract class BaseReportController extends Controller
{
    /**
     * Apply common filters to query
     */
    protected function applyFilters(Builder $query, array $filters): Builder
    {
        // Date range filtering - Prioritize issue_date if it exists on the model
        $dateColumn = method_exists($query->getModel(), 'getIssueDateColumn') ? 'issue_date' : 'created_at';

        if (!empty($filters['date_from'])) {
            $query->where(function ($q) use ($dateColumn, $filters) {
                if ($dateColumn === 'issue_date') {
                    $q->whereDate('issue_date', '>=', $filters['date_from'])
                        ->orWhere(function ($sq) use ($filters) {
                            $sq->whereNull('issue_date')->whereDate('created_at', '>=', $filters['date_from']);
                        });
                } else {
                    $q->whereDate($dateColumn, '>=', $filters['date_from']);
                }
            });
        }

        if (!empty($filters['date_to'])) {
            $query->where(function ($q) use ($dateColumn, $filters) {
                if ($dateColumn === 'issue_date') {
                    $q->whereDate('issue_date', '<=', $filters['date_to'])
                        ->orWhere(function ($sq) use ($filters) {
                            $sq->whereNull('issue_date')->whereDate('created_at', '<=', $filters['date_to']);
                        });
                } else {
                    $q->whereDate($dateColumn, '<=', $filters['date_to']);
                }
            });
        }

        // Always use the middleware-authorized company, never a caller-provided fallback.
        $company = request()->attributes->get(\App\Http\Middleware\EnsureReportAccess::CONTEXT);
        abort_unless($company, 403);
        $query->where($query->getModel()->qualifyColumn('company_id'), $company);

        // User/Customer filtering
        if (!empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }

        // Product filtering
        if (!empty($filters['product_id'])) {
            $query->whereHas('items', function ($q) use ($filters) {
                $q->where('product_id', $filters['product_id']);
            });
        }

        // Status filtering
        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query;
    }

    /**
     * Group data by period (day, week, month, year)
     */
    protected function groupByPeriod($query, string $period = 'day'): Collection
    {
        $isSqlite = \DB::getDriverName() === 'sqlite';
        $dateFormat = match ($period) {
            'day' => '%Y-%m-%d',
            'week' => $isSqlite ? '%Y-%W' : '%Y-%u',
            'month' => '%Y-%m',
            'year' => '%Y',
            default => '%Y-%m-%d',
        };

        $dateColumn = method_exists($query->getModel(), 'getIssueDateColumn') ? 'issue_date' : 'created_at';
        $effectiveDateColumn = ($dateColumn === 'issue_date') ? "COALESCE(issue_date, created_at)" : "created_at";

        $selectRaw = $isSqlite
            ? "strftime('{$dateFormat}', {$effectiveDateColumn}) as period"
            : "DATE_FORMAT({$effectiveDateColumn}, '{$dateFormat}') as period";

        return $query->selectRaw("
                {$selectRaw},
                COUNT(*) as count,
                SUM(CASE WHEN invoices.invoice_type_code LIKE '%return%' THEN -invoices.net_amount ELSE invoices.net_amount END) as total_amount,
                SUM(CASE WHEN invoices.invoice_type_code LIKE '%return%' THEN -invoices.net_amount ELSE invoices.net_amount END) as total_sales,
                SUM(CASE WHEN invoices.invoice_type_code LIKE '%return%' THEN -invoices.paid_amount ELSE invoices.paid_amount END) as total_paid,
                SUM(CASE WHEN invoices.invoice_type_code LIKE '%return%' THEN -invoices.remaining_amount ELSE invoices.remaining_amount END) as total_remaining
            ")
            ->groupBy('period')
            ->orderBy('period')
            ->get();
    }

    /**
     * Group by product
     */
    protected function groupByProduct($query): Collection
    {
        $subQuery = (clone $query)->select('id');

        return \DB::table('invoice_items')
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->join('products', 'invoice_items.product_id', '=', 'products.id')
            ->whereColumn('products.company_id', 'invoices.company_id')
            ->whereIn('invoices.id', $subQuery)
            ->select([
                'products.id as product_id',
                'products.name as product_name',
                \DB::raw('SUM(CASE WHEN invoices.invoice_type_code LIKE "%return%" THEN -invoice_items.quantity ELSE invoice_items.quantity END) as total_quantity'),
                \DB::raw('SUM(CASE WHEN invoices.invoice_type_code LIKE "%return%" THEN -invoice_items.total ELSE invoice_items.total END) as total_sales'),
                \DB::raw('COUNT(DISTINCT invoices.id) as invoice_count'),
                \DB::raw('AVG(invoice_items.unit_price) as avg_price'),
            ])
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('total_sales')
            ->get();
    }

    /**
     * Group by customer/user
     */
    protected function groupByCustomer($query): Collection
    {
        return $query->join('users', 'invoices.user_id', '=', 'users.id')
            ->select([
                'invoices.user_id',
                'users.full_name as customer_name',
                \DB::raw('COUNT(*) as invoice_count'),
                \DB::raw('SUM(CASE WHEN invoices.invoice_type_code LIKE "%return%" THEN -invoices.net_amount ELSE invoices.net_amount END) as total_amount'),
                \DB::raw('SUM(CASE WHEN invoices.invoice_type_code LIKE "%return%" THEN -invoices.paid_amount ELSE invoices.paid_amount END) as total_paid'),
                \DB::raw('SUM(CASE WHEN invoices.invoice_type_code LIKE "%return%" THEN -invoices.remaining_amount ELSE invoices.remaining_amount END) as total_remaining'),
                \DB::raw('AVG(CASE WHEN invoices.invoice_type_code LIKE "%return%" THEN -invoices.net_amount ELSE invoices.net_amount END) as avg_invoice')
            ])
            ->groupBy('invoices.user_id', 'users.full_name')
            ->orderByDesc('total_amount')
            ->get();
    }

    /**
     * Calculate summary statistics
     */
    protected function calculateSummary($query): array
    {
        $stats = $query->selectRaw('
            COUNT(*) as total_invoices,
            SUM(CASE WHEN invoice_type_code LIKE "%return%" THEN -net_amount ELSE net_amount END) as total_amount,
            SUM(CASE WHEN invoice_type_code LIKE "%return%" THEN -paid_amount ELSE paid_amount END) as total_paid,
            SUM(CASE WHEN invoice_type_code LIKE "%return%" THEN -remaining_amount ELSE remaining_amount END) as total_remaining,
            SUM(CASE WHEN invoice_type_code LIKE "%return%" THEN -total_tax ELSE total_tax END) as total_tax,
            SUM(CASE WHEN invoice_type_code LIKE "%return%" THEN -total_discount ELSE total_discount END) as total_discount,
            AVG(CASE WHEN invoice_type_code LIKE "%return%" THEN -net_amount ELSE net_amount END) as average_invoice
        ')->first();

        return [
            'total_invoices' => (int) $stats->total_invoices,
            'total_amount' => round((float) $stats->total_amount, 2),
            'total_sales' => round((float) $stats->total_amount, 2),
            'total_paid' => round((float) $stats->total_paid, 2),
            'total_remaining' => round((float) $stats->total_remaining, 2),
            'average_invoice' => round((float) $stats->average_invoice, 2),
            'total_tax' => round((float) $stats->total_tax, 2),
            'total_discount' => round((float) $stats->total_discount, 2),
        ];
    }

    /**
     * Export report to different formats
     */
    protected function export($data, string $format, string $filename = 'report')
    {
        return match ($format) {
            'pdf' => $this->exportPDF($data, $filename),
            'excel' => $this->exportExcel($data, $filename),
            'csv' => $this->exportCSV($data, $filename),
            default => $data,
        };
    }

    /**
     * Export to PDF using PDFService
     */
    protected function exportPDF($data, string $filename)
    {
        try {
            return app(\App\Services\PDFService::class)->generateReportPDF($data, 'report', $filename);
        } catch (\Exception $e) {
            \Log::error('PDF export failed: ' . $e->getMessage());

            // Fallback to JSON if PDF fails
            return response()->json([
                'message' => 'PDF export temporarily unavailable, here is the data',
                'data' => $data,
            ]);
        }
    }

    /**
     * Export to Excel
     */
    protected function exportExcel($data, string $filename)
    {
        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\ReportsExport($data),
            "{$filename}.xlsx"
        );
    }

    /**
     * Export to CSV
     */
    protected function exportCSV($data, string $filename)
    {
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}.csv\"",
        ];

        $callback = function () use ($data) {
            $file = fopen('php://output', 'w');

            // Write headers
            if (!empty($data) && is_array($data)) {
                $firstRow = reset($data);
                if (is_array($firstRow) || is_object($firstRow)) {
                    $headers = array_keys((array) $firstRow);
                    fputcsv($file, $headers);
                }
            }

            // Write data
            foreach ($data as $row) {
                fputcsv($file, (array) $row);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Validate common report filters
     */
    protected function validateFilters(Request $request): array
    {
        $data = $request->validate([
            'date_from' => 'nullable', // Flexible date validation
            'date_to' => 'nullable',
            'company_id' => 'required|integer',
            'user_id' => 'nullable|exists:users,id',
            'product_id' => 'nullable|exists:products,id',
            'status' => 'nullable|string',
            'group_by' => 'nullable|in:day,week,month,year,product,customer',
            'export' => 'nullable|in:pdf,excel,csv',
            'per_page' => 'nullable|integer|min:10|max:100',
        ]);

        $data['company_id'] = $request->attributes->get(\App\Http\Middleware\EnsureReportAccess::CONTEXT);
        abort_unless($data['company_id'], 403);

        // Normalize dates to Y-m-d
        if (!empty($data['date_from'])) {
            try {
                $data['date_from'] = \Carbon\Carbon::parse($data['date_from'])->toDateString();
            } catch (\Exception $e) {
                $data['date_from'] = null;
            }
        }

        if (!empty($data['date_to'])) {
            try {
                $data['date_to'] = \Carbon\Carbon::parse($data['date_to'])->toDateString();
            } catch (\Exception $e) {
                $data['date_to'] = null;
            }
        }

        return $data;
    }

    /**
     * Fill date gaps in a collection with zero values.
     */
    protected function fillDateGaps(Collection $data, string $dateFrom, string $dateTo, string $period = 'day'): Collection
    {
        $startDate = \Carbon\Carbon::parse($dateFrom);
        $endDate = \Carbon\Carbon::parse($dateTo);
        $keyedData = $data->keyBy('period');
        $filled = collect();

        for ($date = $startDate->copy(); $date->lte($endDate); ) {
            $format = match ($period) {
                'day' => 'Y-m-d',
                'month' => 'Y-m',
                'year' => 'Y',
                default => 'Y-m-d',
            };

            $periodStr = $date->format($format);
            $entry = $keyedData->get($periodStr);

            if ($entry) {
                $filled->push($entry);
            } else {
                $filled->push([
                    'period' => $periodStr,
                    'count' => 0,
                    'total_amount' => 0,
                    'total_sales' => 0,
                    'total_paid' => 0,
                    'total_remaining' => 0,
                ]);
            }

            // Increment date based on period
            if ($period === 'day')
                $date->addDay();
            elseif ($period === 'month')
                $date->addMonth();
            elseif ($period === 'year')
                $date->addYear();
            else
                $date->addDay();
        }

        return $filled;
    }
}
