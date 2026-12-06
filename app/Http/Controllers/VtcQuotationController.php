<?php

namespace App\Http\Controllers;

use App\Filament\Resources\VtcRides\VtcRideResource;
use App\Models\CompanySettings;
use App\Models\VtcQuotation;
use App\Models\VtcRide;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

class VtcQuotationController extends Controller
{
    public function show(VtcQuotation $quotation): Response
    {
        abort_unless(VtcRideResource::canView($quotation->ride), 404);
        return Pdf::loadView('vtc-quotations.pdf', ['snapshot' => $quotation->snapshot, 'number' => $quotation->number, 'test' => false])
            ->setPaper('a4')->stream($quotation->number.'.pdf');
    }

    public function preview(VtcRide $vtcRide): Response
    {
        abort_unless(VtcRideResource::canView($vtcRide), 404);
        $customer = $vtcRide->customerContact();
        $snapshot = [
            'name' => $customer['name'], 'address' => $customer['address'],
            'city' => $customer['city'], 'country' => $customer['country'],
            'phone' => $customer['phone'], 'email' => $customer['email'],
            'pickup_address' => $vtcRide->pickup_address,
            'demo_route' => $vtcRide->demo_route,
            'road_distance_m' => $vtcRide->road_distance_m,
            'destination' => $vtcRide->destination, 'date' => $vtcRide->performed_at?->format('Y-m-d H:i'),
            'reference' => $vtcRide->reference, 'price_ht' => $vtcRide->price_ht,
            'discount' => $vtcRide->discount_amount, 'total_ht' => $vtcRide->total_ht,
            'tax_rate' => $vtcRide->tax_rate, 'tax_amount' => $vtcRide->tax_amount,
            'total_ttc' => $vtcRide->total_ttc, 'legal_mention' => $vtcRide->legal_mention,
            'seller' => CompanySettings::current()->only(['legal_name', 'address', 'postal_code', 'city', 'country', 'siren', 'vat_number']),
        ];
        $contact = session()->pull('vtc_quote_preview.'.$vtcRide->id, []);
        foreach (['name', 'address', 'city', 'country', 'phone', 'email'] as $field) {
            if (array_key_exists($field, $contact)) {
                $snapshot[$field] = $contact[$field];
            }
        }
        return Pdf::loadView('vtc-quotations.pdf', ['snapshot' => $snapshot, 'number' => null, 'test' => true])
            ->setPaper('a4')->stream('devis-test.pdf');
    }
}
