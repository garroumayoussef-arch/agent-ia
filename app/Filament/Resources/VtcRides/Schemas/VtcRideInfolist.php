<?php

namespace App\Filament\Resources\VtcRides\Schemas;

use App\Filament\Resources\VtcRides\Tables\VtcRidesTable;
use App\Models\VtcRide;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * N'affiche QUE les valeurs déjà calculées et stockées sur VtcRide —
 * aucun recalcul ici. Pour une course confirmée, ce sont donc les
 * valeurs historiques réellement figées qui s'affichent, qu'un
 * TaxRate ou un FiscalSetting ait changé depuis ou non.
 */
class VtcRideInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Course VTC')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('reference')
                            ->label('Référence de course / Ride reference'),

                        TextEntry::make('status')
                            ->label('Statut')
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => VtcRidesTable::statusLabel($state))
                            ->color(fn (string $state): string => VtcRidesTable::statusColor($state)),

                        TextEntry::make('performed_at')
                            ->label('Date de prestation')
                            ->dateTime('d/m/Y H:i')
                            ->placeholder('-'),

                        TextEntry::make('platform')
                            ->label('Plateforme')
                            ->placeholder('-'),

                        TextEntry::make('pickup_address')->label('Adresse de prise en charge')->placeholder('-'),

                        TextEntry::make('destination')
                            ->label('Destination')
                            ->placeholder('-'),

                        TextEntry::make('road_distance_m')
                            ->label('Distance estimée / Estimated distance')
                            ->state(fn (VtcRide $record): string => $record->road_distance_m === null ? 'Distance indisponible' : number_format($record->road_distance_m / 1000, 1, ',', ' ').' km'),

                        TextEntry::make('customer.name')
                            ->label('Client')
                            ->placeholder('-'),

                        TextEntry::make('driver.name')
                            ->label('Chauffeur')
                            ->placeholder('-'),

                        TextEntry::make('vehicle.plate_number')
                            ->label('Véhicule')
                            ->placeholder('-'),

                        TextEntry::make('user.name')
                            ->label('Créé par')
                            ->placeholder('Système / import'),
                    ]),

                Section::make('Facturation')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('quotation_invoice_status')->label('Devis et facture')
                            ->state(function (VtcRide $record): string {
                                $quote = \App\Models\VtcQuotation::where('vtc_ride_id', $record->id)->first();
                                if (! $quote) return $record->demo_route ? 'Facture indisponible : trajet TEST simulé ; créez une course non simulée et son devis.' : 'Facture indisponible : créez d’abord un devis enregistré.';
                                if (! $quote->isAccepted()) return 'Facture indisponible : acceptez le devis '.$quote->number.'.';
                                if (\App\Models\Invoice::where('vtc_ride_id', $record->id)->whereNotNull('vtc_quotation_id')->exists()) return 'Facture disponible : devis '.$quote->number.' accepté.';
                                $missing = [];
                                foreach (['name' => 'nom complet', 'address' => 'adresse', 'city' => 'ville', 'country' => 'pays', 'email' => 'e-mail', 'phone' => 'téléphone'] as $field => $label) if (blank($quote->snapshot[$field] ?? null)) $missing[] = $label;
                                if ($missing) return 'Facture indisponible : champs manquants dans le devis figé : '.implode(', ', $missing).'. Un devis corrigé est nécessaire.';
                                try { \App\Models\CompanySettings::current()->assertReadyForInvoicing(); }
                                catch (\Exception $e) { return 'Facture indisponible : informations de société incomplètes.'; }
                                return 'Devis '.$quote->number.' accepté : vous pouvez générer la facture.';
                            })->columnSpanFull(),
                        // ->state() (pas ->formatStateUsing()) partout
                        // ci-dessous où la colonne peut être NULL :
                        // Filament n'invoque formatStateUsing() que si
                        // l'état brut n'est pas déjà NULL, ce qui
                        // court-circuiterait silencieusement notre "-"
                        // explicite. ->state() calcule l'affichage à
                        // partir du $record, sans ce raccourci — vérifié
                        // en pratique : la valeur "TVA non résolue"
                        // n'apparaissait jamais tant que ce n'était pas
                        // corrigé.
                        TextEntry::make('price_ht')
                            ->label('Prix HT saisi')
                            ->state(fn (VtcRide $record): string => VtcRidesTable::formatMoneyOrDash($record->price_ht)),

                        TextEntry::make('discount_amount')
                            ->label('Remise')
                            ->state(fn (VtcRide $record): string => VtcRidesTable::formatMoneyOrDash($record->discount_amount)),

                        TextEntry::make('total_ht')
                            ->label('Montant HT (après remise)')
                            ->state(fn (VtcRide $record): string => VtcRidesTable::formatMoneyOrDash($record->total_ht)),

                        TextEntry::make('taxRate.label')
                            ->label('Taux de TVA (référence)')
                            ->placeholder('Aucun taux résolu'),

                        TextEntry::make('tax_rate')
                            ->label('Taux appliqué')
                            ->state(fn (VtcRide $record): string => $record->tax_rate !== null ? "{$record->tax_rate} %" : '-'),

                        TextEntry::make('tax_status')
                            ->label('Statut fiscal')
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => VtcRidesTable::taxStatusLabel($state))
                            ->color(fn (string $state): string => VtcRidesTable::taxStatusColor($state)),

                        TextEntry::make('tax_amount')
                            ->label('Montant de la TVA')
                            ->state(fn (VtcRide $record): string => VtcRidesTable::formatTaxAmount($record)),

                        TextEntry::make('total_ttc')
                            ->label('Total TTC')
                            ->state(fn (VtcRide $record): string => VtcRidesTable::formatMoneyOrDash($record->total_ttc)),
                    ]),

                Section::make('Mention légale')
                    ->schema([
                        TextEntry::make('legal_mention')
                            ->label(''),
                    ])
                    ->visible(fn (?VtcRide $record): bool => filled($record?->legal_mention)),

                Section::make('Notes')
                    ->schema([
                        TextEntry::make('notes')
                            ->label('')
                            ->placeholder('-'),
                    ])
                    ->visible(fn (?VtcRide $record): bool => filled($record?->notes)),
            ]);
    }
}
