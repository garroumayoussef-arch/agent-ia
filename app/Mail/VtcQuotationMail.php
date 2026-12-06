<?php

namespace App\Mail;

use App\Models\CompanySettings;
use App\Models\VtcQuotation;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class VtcQuotationMail extends Mailable implements ShouldQueueAfterCommit
{
    use Queueable, SerializesModels;

    public function __construct(public VtcQuotation $quotation) {}

    public function envelope(): Envelope
    {
        CompanySettings::current()->assertReadyForInvoicing();
        return new Envelope(subject: 'Devis / Quotation '.$this->quotation->number);
    }

    public function content(): Content
    {
        CompanySettings::current()->assertReadyForInvoicing();
        return new Content(view: 'emails.vtc-quotation');
    }

    public function attachments(): array
    {
        CompanySettings::current()->assertReadyForInvoicing();
        return [Attachment::fromData(fn () => Pdf::loadView('vtc-quotations.pdf', [
            'snapshot' => $this->quotation->snapshot, 'number' => $this->quotation->number, 'test' => false,
        ])->setPaper('a4')->output(), $this->quotation->number.'.pdf')->withMime('application/pdf')];
    }
}
