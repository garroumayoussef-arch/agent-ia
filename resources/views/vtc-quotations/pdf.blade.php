<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:12px} .test{color:#c00;font-size:36px;font-weight:bold} table{width:100%;border-collapse:collapse} td{padding:5px;border-bottom:1px solid #ddd}</style></head>
<body>
<table style="border:0"><tr><td style="border:0"><img src="{{ public_path('images/branding/logoMagarrou.jpeg') }}" alt="MAGARROU" style="max-width:160px;max-height:70px"></td><td style="border:0;text-align:right;font-size:18px;font-weight:bold">{{ isset($invoice) || (isset($title) && str_starts_with($title, 'Facture')) ? 'Facture' : 'Devis' }}@if($number) n° {{ $number }} @else — TEST @endif</td></tr></table>
@if($test)<div class="test">TEST</div>@endif
@if($test && !empty($snapshot['pickup_address']))<p>Adresse de prise en charge / Pickup address : {{ $snapshot['pickup_address'] }}</p>@endif
@if(isset($invoice))<p>Date de facture / Invoice date : {{ $invoice->issued_at->format('d/m/Y') }}<br>Devis / Quotation : {{ $invoice->vtcQuotation->number }}</p>@endif
<table style="margin:20px 0"><tr>
<td style="width:50%;vertical-align:top"><strong>Entreprise / Company</strong><br>{{ $snapshot['seller']['legal_name'] ?? '' }}<br>{{ $snapshot['seller']['address'] ?? '' }}<br>{{ $snapshot['seller']['postal_code'] ?? '' }} {{ $snapshot['seller']['city'] ?? '' }} {{ $snapshot['seller']['country'] ?? '' }}<br>SIREN : {{ $snapshot['seller']['siren'] ?? '' }} — TVA / VAT : {{ $snapshot['seller']['vat_number'] ?? '' }}</td>
<td style="width:50%;vertical-align:top"><strong>Client / Customer</strong><br>Nom / Name : {{ $snapshot['name'] ?? '—' }}<br>Adresse / Address : {{ $snapshot['address'] ?? '—' }}<br>Ville / City : {{ $snapshot['city'] ?? '—' }}<br>Pays / Country : {{ $snapshot['country'] ?? '—' }}<br>E-mail : {{ $snapshot['email'] ?? '—' }}<br>Téléphone / Phone : {{ $snapshot['phone'] ?? '—' }}</td>
</tr></table>
<table>
@foreach(['reference' => 'Référence de course / Ride reference', 'destination' => 'Destination', 'date' => 'Date / Date', 'price_ht' => 'Prix HT / Price excl. VAT', 'discount' => 'Remise / Discount', 'total_ht' => 'Total HT / Total excl. VAT', 'tax_rate' => 'Taux de TVA / VAT rate', 'tax_amount' => 'TVA / VAT', 'total_ttc' => 'Total TTC / Total incl. VAT'] as $key => $label)
<tr><td>{{ $label }}</td><td>{{ $snapshot[$key] ?? '—' }}@if(in_array($key, ['price_ht','discount','total_ht','tax_amount','total_ttc'])) €@elseif($key === 'tax_rate' && isset($snapshot[$key])) %@endif</td></tr>
@if($key === 'destination')
<tr><td>@if(($test && !empty($snapshot['demo_route'])) || isset($snapshot['road_distance_m'])) Distance estimée / Estimated distance @else Distance indisponible / Distance unavailable @endif</td><td>@if($test && !empty($snapshot['demo_route'])) {{ number_format($snapshot['demo_route']['distance_m'] / 1000, 1, ',', ' ') }} km — TEST simulé @elseif(isset($snapshot['road_distance_m'])) {{ number_format($snapshot['road_distance_m'] / 1000, 1, ',', ' ') }} km @endif</td></tr>
@endif
@endforeach
</table><p>{{ $snapshot['legal_mention'] ?? '' }}</p>
@if($test && !empty($snapshot['demo_route']))
<div style="page-break-before: always">
<h2>TRAJET SIMULÉ — données fictives, sans TomTom</h2>
<p>Distance routière simulée : {{ number_format($snapshot['demo_route']['distance_m'] / 1000, 1, ',', ' ') }} km<br>
Durée estimée simulée : {{ (int) ($snapshot['demo_route']['duration_s'] / 60) }} min à l’heure de départ indiquée<br>
Trafic indisponible<br>Axes simulés : {{ implode(' ; ', $snapshot['demo_route']['axes']) }}</p>
<p>Schéma simulé — ne représente pas une carte ni un itinéraire réels :</p>
@php($map = '<svg xmlns="http://www.w3.org/2000/svg" width="500" height="155" viewBox="0 0 500 155"><rect width="500" height="155" fill="#eef1ee"/><path d="M0 40 H500 M0 110 H500 M90 0 V155 M230 0 V155 M390 0 V155" stroke="#d0d5d0" stroke-width="5"/><path d="M40 118 L90 118 L180 65 L300 65 L390 30 L460 30" fill="none" stroke="#174e9a" stroke-width="7"/><circle cx="40" cy="118" r="8" fill="#19733d"/><circle cx="460" cy="30" r="8" fill="#b52124"/></svg>')
<img src="data:image/svg+xml;base64,{{ base64_encode($map) }}" width="500" height="155" alt="Schéma de trajet fictif">
</div>
@endif
@if(isset($invoice))
<p>{{ $invoice->seller_legal_form }} @if($invoice->seller_share_capital) — Capital : {{ $invoice->seller_share_capital }} € @endif<br>
SIRET : {{ $invoice->seller_siret }} — RCS : {{ $invoice->seller_rcs_city }}<br>
{{ $invoice->vat_exemption_mention_snapshot }}<br>{{ $invoice->payment_terms_snapshot }}<br>{{ $invoice->discount_terms_snapshot }}<br>{{ $invoice->late_penalty_snapshot }}</p>
@endif
<p>Merci d’avoir choisi MAGARROU / Thank you for choosing MAGARROU.<br>Assistance et réservation / Assistance and bookings : +33 6 69 60 80 46</p>
</body></html>
