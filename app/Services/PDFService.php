<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class PDFService
{
    /**
     * Generate Invoice PDF
     *
     * @param Invoice $invoice
     * @return \Illuminate\Http\Response
     */
    public function generateInvoicePDF(Invoice|\Modules\Sales\Models\Invoice $invoice)
    {
        // Load relationships
        $invoice->load(['items.product', 'items.variant', 'customer', 'company', 'invoiceType', 'payments']);

        // Generate PDF
        $pdf = Pdf::loadView('pdf.invoice', [
            'invoice' => $invoice,
            'company' => $invoice->company,
            'customer' => $invoice->customer,
            'items' => $invoice->items,
            'financials' => $this->prepareFinancialsForInvoice($invoice),
        ]);

        // Set paper size and orientation
        $pdf->setPaper('a4', 'portrait');

        // Return download response
        return $pdf->download("invoice_{$invoice->invoice_number}.pdf");
    }

    /**
     * Generate Invoice PDF and return as string (for email)
     *
     * @param Invoice $invoice
     * @return string
     */
    public function generateInvoicePDFString(Invoice $invoice): string
    {
        $invoice->load(['items.product', 'items.variant', 'customer', 'company', 'invoiceType', 'payments']);

        $pdf = Pdf::loadView('pdf.invoice', [
            'invoice' => $invoice,
            'company' => $invoice->company,
            'customer' => $invoice->customer,
            'items' => $invoice->items,
            'financials' => $this->prepareFinancialsForInvoice($invoice),
        ]);

        return $pdf->output();
    }

    /**
     * Generate Receipt PDF
     *
     * @param InvoicePayment $payment
     * @return \Illuminate\Http\Response
     */
    public function generateReceiptPDF(InvoicePayment $payment)
    {
        $payment->load(['invoice.customer', 'invoice.company', 'paymentMethod', 'cashBox']);

        $pdf = Pdf::loadView('pdf.receipt', [
            'payment' => $payment,
            'invoice' => $payment->invoice,
            'company' => $payment->invoice->company,
            'customer' => $payment->invoice->customer,
            'financials' => $this->prepareFinancialsForPayment($payment),
        ]);

        $pdf->setPaper('a4', 'portrait');

        return $pdf->download("receipt_{$payment->id}.pdf");
    }

    /**
     * Prepare formal financial data for Invoice PDF
     */
    private function prepareFinancialsForInvoice(Invoice|\Modules\Sales\Models\Invoice $invoice): array
    {
        return [
            'gross_amount' => number_format($invoice->gross_amount, 2),
            'total_discount' => number_format($invoice->total_discount, 2),
            'total_tax' => number_format($invoice->total_tax, 2),
            'net_amount' => number_format($invoice->net_amount, 2),
            'paid_amount' => number_format($invoice->paid_amount, 2),
            'remaining_amount' => number_format(abs($invoice->remaining_amount), 2),
            'remaining_label' => $invoice->remaining_amount >= 0 ? 'المبلغ المتبقي' : 'فائض سداد (رصيد)',
            
            // Previous balance integration if applicable
            'previous_balance' => number_format(abs($invoice->previous_balance), 2),
            'previous_balance_label' => $invoice->previous_balance >= 0 ? 'مديونية سابقة' : 'رصيد سابق متوفر',
            
            'total_account_balance' => number_format(abs($invoice->user_balance_after), 2),
            'total_account_label' => $invoice->user_balance_after >= 0 ? 'صافي الحساب (مطلوب)' : 'صافي الحساب (فائض)',
        ];
    }

    /**
     * Prepare formal financial data for Payment Receipt PDF
     */
    private function prepareFinancialsForPayment(InvoicePayment $payment): array
    {
        $invoice = $payment->invoice;
        return [
            'payment_amount' => number_format($payment->amount, 2),
            'invoice_net' => number_format($invoice->net_amount, 2),
            'invoice_paid' => number_format($invoice->paid_amount, 2),
            'invoice_remaining' => number_format(abs($invoice->remaining_amount), 2),
            'invoice_remaining_label' => $invoice->remaining_amount >= 0 ? 'المبلغ المتبقي بعد السداد' : 'رصيد زائد متوفر',
        ];
    }

    /**
     * Generate Report PDF
     *
     * @param array $data
     * @param string $template
     * @param string $filename
     * @return \Illuminate\Http\Response
     */
    public function generateReportPDF(array $data, string $template = 'report', string $filename = 'report'): \Illuminate\Http\Response
    {
        $pdf = Pdf::loadView("pdf.reports.{$template}", $data);

        $pdf->setPaper('a4', 'portrait');

        return $pdf->download("{$filename}.pdf");
    }

    /**
     * Email PDF
     *
     * @param Invoice $invoice
     * @param array $recipients
     * @param string $subject
     * @return bool
     */
    public function emailInvoicePDF(Invoice $invoice, array $recipients, string $subject = null): bool
    {
        try {
            $pdfContent = $this->generateInvoicePDFString($invoice);
            $subject = $subject ?? "فاتورة رقم {$invoice->invoice_number}";

            Mail::send('emails.invoice', ['invoice' => $invoice], function ($message) use ($recipients, $subject, $pdfContent, $invoice) {
                $message->to($recipients)
                    ->subject($subject)
                    ->attachData($pdfContent, "invoice_{$invoice->invoice_number}.pdf", [
                        'mime' => 'application/pdf',
                    ]);
            });

            return true;
        } catch (\Exception $e) {
            \Log::error('Failed to email PDF: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Save PDF to storage
     *
     * @param Invoice $invoice
     * @param string $disk
     * @return string|false Path to saved file or false on failure
     */
    public function saveInvoicePDF(Invoice $invoice, string $disk = 'local')
    {
        try {
            $pdfContent = $this->generateInvoicePDFString($invoice);
            $filename = "invoices/invoice_{$invoice->invoice_number}_{$invoice->id}.pdf";

            Storage::disk($disk)->put($filename, $pdfContent);

            return $filename;
        } catch (\Exception $e) {
            \Log::error('Failed to save PDF: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Generate PDF for multiple invoices (batch)
     *
     * @param \Illuminate\Support\Collection $invoices
     * @return \Illuminate\Http\Response
     */
    public function generateBatchInvoicesPDF($invoices)
    {
        $invoices->load(['items.product', 'customer', 'company']);

        $pdf = Pdf::loadView('pdf.batch_invoices', [
            'invoices' => $invoices,
        ]);

        $pdf->setPaper('a4', 'portrait');

        return $pdf->download("invoices_batch_" . now()->format('Y-m-d') . ".pdf");
    }
}
