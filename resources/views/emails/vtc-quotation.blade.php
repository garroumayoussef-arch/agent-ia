<!doctype html><html lang="fr"><body>
<p>Bonjour {{ $quotation->snapshot['name'] }}, / Hello {{ $quotation->snapshot['name'] }},</p>
<p>Veuillez trouver votre devis en pièce jointe. / Please find your quotation attached.</p>
<p>Merci d’avoir choisi MAGARROU. / Thank you for choosing MAGARROU.</p>
<p>Assistance et réservation / Assistance and bookings : 06 69 60 80 46 / +33 6 69 60 80 46</p>
<img src="{{ $message->embed(public_path('images/branding/logoMagarrou.jpeg')) }}" alt="MAGARROU" width="150">
</body></html>
