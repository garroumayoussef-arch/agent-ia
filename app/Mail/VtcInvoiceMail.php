<?php

namespace App\Mail;

use App\Http\Controllers\VtcInvoiceController;
use App\Models\CompanySettings;
use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class VtcInvoiceMail extends Mailable implements ShouldQueueAfterCommit
{
    use Queueable, SerializesModels;

    public function __construct(public Invoice $invoice) {}

    public function envelope(): Envelope
    {
        CompanySettings::current()->assertReadyForInvoicing();
        return new Envelope(subject: 'Facture / Invoice '.$this->invoice->number);
    }

    public function content(): Content
    {
        CompanySettings::current()->assertReadyForInvoicing();
        return new Content(view: 'emails.vtc-invoice');
    }

    public function attachments(): array
    {
        CompanySettings::current()->assertReadyForInvoicing();
        return [Attachment::fromData(fn () => Pdf::loadView('vtc-quotations.pdf', [
            'snapshot' => VtcInvoiceController::snapshot($this->invoice), 'number' => $this->invoice->number,
            'test' => false, 'title' => 'Facture / Invoice', 'invoice' => $this->invoice,
        ])->setPaper('a4')->output(), $this->invoice->number.'.pdf')->withMime('application/pdf')];
    }
}
