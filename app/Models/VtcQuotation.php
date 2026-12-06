<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class VtcQuotation extends Model
{
    protected $guarded = [];

    protected $casts = ['snapshot' => 'array'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Un devis émis est immuable.'));
        static::deleting(fn () => throw new \LogicException('Un devis émis ne peut pas être supprimé.'));
    }

    public function ride(): BelongsTo
    {
        return $this->belongsTo(VtcRide::class, 'vtc_ride_id');
    }

    public function isAccepted(): bool
    {
        return DB::table('vtc_quotation_acceptances')->where('vtc_quotation_id', $this->id)->exists();
    }

    public function accept(): void
    {
        DB::table('vtc_quotation_acceptances')->insertOrIgnore([
            'vtc_quotation_id' => $this->id, 'accepted_at' => now(), 'user_id' => auth()->id(),
        ]);
    }

    public static function issue(VtcRide $ride, array $contact): self
    {
        if ($ride->demo_route !== null) {
            throw new \DomainException('Un trajet simulé est réservé à l’aperçu TEST ; aucun devis ne peut être émis.');
        }
        CompanySettings::current()->assertReadyForInvoicing();

        return DB::transaction(function () use ($ride, $contact): self {
            $ride = VtcRide::whereKey($ride->id)->lockForUpdate()->firstOrFail();
            if ($ride->demo_route !== null) {
                throw new \DomainException('Un trajet simulé est réservé à l’aperçu TEST ; aucun devis ne peut être émis.');
            }
            $existing = static::where('vtc_ride_id', $ride->id)->first();
            if ($existing) {
                return $existing;
            }
            if ($ride->status !== VtcRide::STATUS_CONFIRMED || $ride->total_ttc === null || blank($ride->destination) || $ride->performed_at === null) {
                throw new \DomainException('Confirmez la course et renseignez sa destination, sa date et son prix.');
            }
            $missing = [];
            foreach (['name' => 'nom complet', 'address' => 'adresse du client', 'city' => 'ville', 'country' => 'pays', 'phone' => 'téléphone', 'email' => 'e-mail'] as $field => $label) {
                if (blank($contact[$field] ?? null)) $missing[] = $label;
            }
            if ($missing !== []) {
                throw new \DomainException('Champs client manquants : '.implode(', ', $missing).'.');
            }
            if (! filter_var($contact['email'], FILTER_VALIDATE_EMAIL)) {
                throw new \DomainException('L’adresse e-mail du client est invalide.');
            }
            DB::table('vtc_document_sequences')->insertOrIgnore(['series' => 'DEV', 'last_number' => 0]);
            $sequence = DB::table('vtc_document_sequences')->where('series', 'DEV')->lockForUpdate()->first();
            $next = $sequence->last_number + 1;
            if (DB::table('vtc_document_sequences')->where('series', 'DEV')->where('last_number', $sequence->last_number)->update(['last_number' => $next]) !== 1) {
                throw new \RuntimeException('Conflit de numérotation du devis.');
            }
            $company = CompanySettings::current();
            return static::create([
                'vtc_ride_id' => $ride->id,
                'number' => sprintf('DEV-%04d', $next),
                'snapshot' => [
                    'name' => $contact['name'], 'address' => $contact['address'], 'city' => $contact['city'], 'country' => $contact['country'],
                    'phone' => $contact['phone'], 'email' => $contact['email'],
                    'customer_id' => $ride->customer_id,
                    'customer_type' => $ride->customer?->customer_type,
                    'customer_company' => $ride->customer?->company,
                    'customer_country' => $contact['country'],
                    'customer_siren' => $ride->customer?->siren,
                    'customer_vat_number' => $ride->customer?->vat_number,
                    'destination' => $ride->destination, 'road_distance_m' => $ride->road_distance_m, 'date' => $ride->performed_at->format('Y-m-d H:i'),
                    'reference' => $ride->reference, 'price_ht' => $ride->price_ht,
                    'discount' => $ride->discount_amount, 'total_ht' => $ride->total_ht,
                    'tax_rate' => $ride->tax_rate, 'tax_amount' => $ride->tax_amount,
                    'tax_status' => $ride->tax_status, 'legal_mention' => $ride->legal_mention,
                    'total_ttc' => $ride->total_ttc,
                    'seller' => $company->only(['legal_name', 'address', 'postal_code', 'city', 'country', 'siren', 'vat_number']),
                ],
            ]);
        }, 5);
    }
}
