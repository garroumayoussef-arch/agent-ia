<?php

namespace App\Http\Controllers;

use App\Filament\Resources\VtcRides\VtcRideResource;
use App\Models\Invoice;
use App\Models\VtcQuotation;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

class VtcInvoiceController extends Controller
{
    public function show(Invoice $invoice): Response
    {
        abort_unless($invoice->vtc_quotation_id && $invoice->vtcRide && VtcRideResource::canView($invoice->vtcRide), 404);
        return Pdf::loadView('vtc-quotations.pdf', ['snapshot' => self::snapshot($invoice), 'number' => $invoice->number, 'test' => false, 'title' => 'Facture / Invoice', 'invoice' => $invoice])->setPaper('a4')->stream($invoice->number.'.pdf');
    }

    public function preview(VtcQuotation $quotation): Response
    {
        abort_unless(VtcRideResource::canView($quotation->ride), 404);
        return Pdf::loadView('vtc-quotations.pdf', ['snapshot' => $quotation->snapshot, 'number' => null, 'test' => true, 'title' => 'Facture / Invoice'])->setPaper('a4')->stream('facture-test.pdf');
    }

    public static function snapshot(Invoice $invoice): array
    {
        $snapshot = $invoice->vtc_quotation_snapshot;
        $snapshot['seller'] = ['legal_name' => $invoice->seller_legal_name, 'address' => $invoice->seller_address,
            'postal_code' => $invoice->seller_postal_code, 'city' => $invoice->seller_city, 'country' => $invoice->seller_country,
            'siren' => $invoice->seller_siren, 'vat_number' => $invoice->seller_vat_number];
        return $snapshot;
    }
}
