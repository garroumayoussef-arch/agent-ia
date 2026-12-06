<?php

namespace App\Filament\Resources\VtcRides\Pages\Concerns;

use App\Filament\Resources\VtcRides\VtcRideResource;
use App\Models\Invoice;
use App\Models\VtcRide;
use App\Models\VtcQuotation;
use App\Models\CompanySettings;
use App\Mail\VtcQuotationMail;
use App\Mail\VtcInvoiceMail;
use App\Filament\Resources\Invoices\InvoiceResource;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;

/**
 * Actions de transition de statut d'une course, partagées entre
 * EditVtcRide et ViewVtcRide. Chacune délègue entièrement la validation
 * métier au modèle (VtcRide::markAsConfirmed()/cancel()) et se contente
 * d'afficher le résultat sous forme de notification Filament plutôt que
 * de laisser remonter une exception brute. Aucune règle de confirmation
 * ni d'annulation n'est dupliquée ici.
 *
 * Étape T26 — ->visible() ne bloque que l'affichage du bouton : un appel
 * Livewire direct/forgé pouvait contourner ces deux actions. ->authorize()
 * réutilise VtcRideResource::canEdit($record) — jamais un simple
 * admin/manager : c'est la seule règle qui reflète correctement "admin/
 * manager, ou le chauffeur propriétaire sur sa propre course en
 * brouillon" (étape 5.5) ; une garde calquée sur HasRoleBasedAuthorization
 * retirerait à tort ce droit légitime au chauffeur. Contrairement à
 * StockTransfer/SalesOrder/PurchaseOrder/Invoice/CreditNote (T25/T26),
 * le risque réel de contournement reste ici quasi nul : canView()/
 * canEdit() filtrent déjà par propriété d'enregistrement en amont, un
 * chauffeur ne peut forger un appel que sur SA PROPRE course brouillon —
 * exactement ce que canEdit() lui autorise déjà. Ajoutée par cohérence
 * architecturale (défense en profondeur), pas pour combler une escalade
 * de privilège démontrée.
 */
trait HasVtcRideWorkflowActions
{
    protected function calculateRoadDistanceAction(): Action
    {
        return Action::make('calculateRoadDistance')->label('Calculer la distance routière')
            ->visible(fn (VtcRide $record): bool => $record->status === VtcRide::STATUS_DRAFT && VtcRideResource::canEdit($record))
            ->authorize(fn (VtcRide $record): bool => $record->status === VtcRide::STATUS_DRAFT && VtcRideResource::canEdit($record))
            ->action(function (VtcRide $record): void {
                $distance = app(\App\Services\VtcRoadRouting::class)->distance((string) $record->pickup_address, (string) $record->destination);
                $record->update(['road_distance_m' => $distance]);
                Notification::make()->title($distance === null ? 'Distance indisponible : vérifiez les adresses et la configuration TomTom.' : 'Distance routière calculée')->send();
            });
    }

    protected function calculateDemoRouteAction(): Action
    {
        return Action::make('calculateDemoRoute')->label('Calculer le trajet TEST simulé')
            ->visible(fn (VtcRide $record): bool => config('app.env') === 'local'
                && str_ends_with(str_replace('\\', '/', (string) config('database.connections.sqlite.database')), '/vtc-preview-demo/preview.sqlite')
                && $record->status === VtcRide::STATUS_DRAFT && VtcRideResource::canEdit($record))
            ->authorize(fn (VtcRide $record): bool => config('app.env') === 'local'
                && str_ends_with(str_replace('\\', '/', (string) config('database.connections.sqlite.database')), '/vtc-preview-demo/preview.sqlite')
                && $record->status === VtcRide::STATUS_DRAFT && VtcRideResource::canEdit($record))
            ->schema([
                Select::make('pickup_choice')->label('Confirmer la prise en charge — propositions simulées')
                    ->options(fn (VtcRide $record): array => ['a' => $record->pickup_address.' — simulation A', 'b' => $record->pickup_address.' — simulation B'])->required(),
                Select::make('destination_choice')->label('Confirmer la destination — propositions simulées')
                    ->options(fn (VtcRide $record): array => ['a' => $record->destination.' — simulation A', 'b' => $record->destination.' — simulation B'])->required(),
            ])
            ->action(function (VtcRide $record, array $data): void {
                if (blank($record->pickup_address) || blank($record->destination) || ! $record->performed_at) {
                    Notification::make()->title('Enregistrez les deux adresses et la date de départ')->danger()->send();
                    return;
                }
                if (! in_array($data['pickup_choice'] ?? null, ['a', 'b'], true) || ! in_array($data['destination_choice'] ?? null, ['a', 'b'], true)) {
                    throw new \InvalidArgumentException('Confirmez les deux propositions simulées.');
                }
                $record->update(['demo_route' => [
                    'distance_m' => 20000, 'duration_s' => 1800, 'traffic_delay_s' => null,
                    'axes' => ['Axe simulé A', 'Axe simulé B'],
                    'pickup_choice' => $data['pickup_choice'], 'destination_choice' => $data['destination_choice'],
                ]]);
                $this->redirect(route('vtc-quotations.preview', $record));
            });
    }

    protected function acceptQuotationAction(): Action
    {
        return Action::make('acceptQuotation')->label('Accepter le devis')
            ->visible(fn (VtcRide $record): bool => ($quotation = VtcQuotation::where('vtc_ride_id', $record->id)->first()) && ! $quotation->isAccepted())
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canView($record))
            ->requiresConfirmation()
            ->action(function (VtcRide $record): void {
                VtcQuotation::where('vtc_ride_id', $record->id)->firstOrFail()->accept();
                Notification::make()->title('Devis accepté')->success()->send();
            });
    }

    protected function generateQuotationInvoiceAction(): Action
    {
        return Action::make('generateQuotationInvoice')->label('Générer la facture')
            ->visible(fn (VtcRide $record): bool => ($quotation = VtcQuotation::where('vtc_ride_id', $record->id)->first()) && $quotation->isAccepted())
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canView($record))
            ->action(function (VtcRide $record): void {
                try {
                    $quotation = VtcQuotation::where('vtc_ride_id', $record->id)->firstOrFail();
                    $existing = Invoice::where('vtc_ride_id', $record->id)->first();
                    if (! $quotation->isAccepted() && ! $existing) { throw new \DomainException('Le devis doit être accepté avant facturation.'); }
                    if ($existing && ! $existing->vtc_quotation_id) {
                        if (! InvoiceResource::canView($existing)) {
                            throw new \RuntimeException('Une facture historique existe déjà pour cette course.');
                        }
                        $this->redirect(route('invoices.pdf', $existing));
                        return;
                    }
                    if ($existing && $existing->vtc_quotation_id) {
                        $this->redirect(route('vtc-invoices.pdf', $existing));
                        return;
                    }
                    try {
                        CompanySettings::current()->assertReadyForInvoicing();
                    } catch (\Exception $e) {
                        $this->redirect(route('vtc-invoices.preview', $quotation));
                        return;
                    }
                    $invoice = Invoice::generateFromVtcQuotation($quotation);
                    if (! $invoice->vtc_quotation_id) {
                        if (! InvoiceResource::canView($invoice)) {
                            throw new \RuntimeException('Une facture historique existe déjà pour cette course.');
                        }
                        $this->redirect(route('invoices.pdf', $invoice));
                        return;
                    }
                    $this->redirect(route('vtc-invoices.pdf', $invoice));
                } catch (\Throwable $e) {
                    Notification::make()->title('Facture impossible')->body($e->getMessage())->danger()->send();
                }
            });
    }

    protected function openQuotationInvoiceAction(): Action
    {
        return Action::make('openQuotationInvoice')->label('Ouvrir la facture')
            ->visible(fn (VtcRide $record): bool => Invoice::where('vtc_ride_id', $record->id)->whereNotNull('vtc_quotation_id')->exists())
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canView($record))
            ->url(fn (VtcRide $record): string => route('vtc-invoices.pdf', Invoice::where('vtc_ride_id', $record->id)->whereNotNull('vtc_quotation_id')->firstOrFail()))
            ->openUrlInNewTab();
    }

    protected function sendQuotationInvoiceAction(): Action
    {
        return Action::make('sendQuotationInvoice')->label('Envoyer la facture')
            ->visible(fn (VtcRide $record): bool => Invoice::where('vtc_ride_id', $record->id)->whereNotNull('vtc_quotation_id')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('vtc_invoice_send_requests')->whereColumn('vtc_invoice_send_requests.invoice_id', 'invoices.id'))->exists())
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canView($record))
            ->action(function (VtcRide $record): void {
                $this->dispatchQuotationInvoice($record, false);
            });
    }

    protected function resendQuotationInvoiceAction(): Action
    {
        return Action::make('resendQuotationInvoice')->label('Renvoyer la facture')
            ->visible(fn (VtcRide $record): bool => Invoice::where('vtc_ride_id', $record->id)->whereNotNull('vtc_quotation_id')
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('vtc_invoice_send_requests')->whereColumn('vtc_invoice_send_requests.invoice_id', 'invoices.id')->where('status', '!=', 'processing'))->exists())
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canView($record))
            ->requiresConfirmation()
            ->action(fn (VtcRide $record) => $this->dispatchQuotationInvoice($record, true));
    }

    private function dispatchQuotationInvoice(VtcRide $record, bool $resend): void
    {
        try {
            $invoice = Invoice::where('vtc_ride_id', $record->id)->whereNotNull('vtc_quotation_id')->firstOrFail();
            $result = app(\App\Services\VtcInvoiceSender::class)->send($invoice, $resend);
            $title = match ($result) {
                'logged' => 'Envoi de test enregistré dans le journal',
                'queued' => 'En attente d’envoi',
                'sent' => 'Facture envoyée',
                default => 'Une demande existe déjà ; utilisez Renvoyer pour un nouvel envoi.',
            };
            Notification::make()->title($title)->success()->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Envoi impossible')->body($e->getMessage())->danger()->send();
        }
    }

    protected function createQuotationAction(): Action
    {
        return Action::make('createQuotation')
            ->label('Créer le devis')
            ->icon('heroicon-o-document-plus')
            ->visible(fn (VtcRide $record): bool => $record->status === VtcRide::STATUS_CONFIRMED)
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canView($record))
            ->fillForm(fn (VtcRide $record): array => $record->customerContact())
            ->schema([
                TextInput::make('name')->label('Nom complet')->required()->maxLength(255),
                TextInput::make('address')->label('Adresse du client')->required()->maxLength(255),
                TextInput::make('city')->label('Ville')->required()->maxLength(255),
                TextInput::make('country')->label('Pays')->required()->maxLength(255),
                TextInput::make('phone')->label('Téléphone')->required()->maxLength(255),
                TextInput::make('email')->label('E-mail')->email()->required()->maxLength(255),
            ])
            ->action(function (VtcRide $record, array $data): void {
                try {
                    CompanySettings::current()->assertReadyForInvoicing();
                } catch (\Exception $e) {
                    session()->put('vtc_quote_preview.'.$record->id, $data);
                    $this->redirect(route('vtc-quotations.preview', $record));
                    return;
                }
                try {
                    $quotation = VtcQuotation::issue($record, $data);
                    $this->redirect(route('vtc-quotations.pdf', $quotation));
                } catch (\Throwable $e) {
                    Notification::make()->title('Devis impossible')->body($e->getMessage())->danger()->send();
                }
            });
    }

    protected function previewQuotationAction(): Action
    {
        return Action::make('previewQuotation')->label('Aperçu TEST du devis')
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canView($record))
            ->url(fn (VtcRide $record): string => route('vtc-quotations.preview', $record))->openUrlInNewTab();
    }

    protected function openQuotationAction(): Action
    {
        return Action::make('openQuotation')->label('Ouvrir le devis')
            ->visible(fn (VtcRide $record): bool => VtcQuotation::where('vtc_ride_id', $record->id)->exists())
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canView($record))
            ->url(fn (VtcRide $record): string => route('vtc-quotations.pdf', VtcQuotation::where('vtc_ride_id', $record->id)->firstOrFail()))
            ->openUrlInNewTab();
    }

    protected function sendQuotationAction(): Action
    {
        return Action::make('sendQuotation')->label('Envoyer le devis')
            ->visible(fn (VtcRide $record): bool => VtcQuotation::where('vtc_ride_id', $record->id)->exists())
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canView($record))
            ->action(function (VtcRide $record): void {
                try {
                    CompanySettings::current()->assertReadyForInvoicing();
                    $quotation = VtcQuotation::where('vtc_ride_id', $record->id)->firstOrFail();
                    Mail::to($quotation->snapshot['email'])->queue(new VtcQuotationMail($quotation));
                    Notification::make()->title('Devis mis en file')->success()->send();
                } catch (\Throwable $e) {
                    Notification::make()->title('Envoi impossible')->body($e->getMessage())->danger()->send();
                }
            });
    }

    protected function confirmRideAction(): Action
    {
        return Action::make('confirmRide')
            ->label('Confirmer la course')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (VtcRide $record): bool => $record->status === VtcRide::STATUS_DRAFT)
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canEdit($record))
            ->authorizationNotification()
            ->authorizationMessage("Vous n'êtes pas autorisé à effectuer cette action sur cette course.")
            ->requiresConfirmation()
            ->action(function (VtcRide $record) {
                try {
                    $record->markAsConfirmed();

                    Notification::make()
                        ->title('Course confirmée')
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title('Confirmation impossible')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Étape 5.7 — annulation. Contrairement à cancelOrderAction() côté
     * PurchaseOrder/SalesOrder (visible depuis plusieurs statuts),
     * VtcRide::cancel() n'autorise la transition que depuis 'draft'
     * (cf. le modèle) : visible() reflète exactement cette même
     * restriction, pour ne jamais proposer une action que le modèle
     * refuserait de toute façon.
     */
    protected function cancelRideAction(): Action
    {
        return Action::make('cancelRide')
            ->label('Annuler')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (VtcRide $record): bool => $record->status === VtcRide::STATUS_DRAFT)
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canEdit($record))
            ->authorizationNotification()
            ->authorizationMessage("Vous n'êtes pas autorisé à effectuer cette action sur cette course.")
            ->requiresConfirmation()
            ->action(function (VtcRide $record) {
                try {
                    $record->cancel();

                    Notification::make()
                        ->title('Course annulée')
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title('Annulation impossible')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Étape 5.9 — reçu récapitulatif imprimable, uniquement pour une
     * course confirmée (le reçu n'a de sens que sur des montants
     * définitifs). Simple lien vers une route dédiée
     * (VtcRideReceiptController) plutôt qu'un ->action() : rien à
     * valider côté serveur au clic, la garde d'accès vit dans le
     * contrôleur (qui réutilise VtcRideResource::canView()).
     *
     * Chantier "facturation légale VTC" (D8, validé) — CONSERVÉ tel
     * quel, sans aucune condition supplémentaire liée à l'existence
     * d'une facture : la facturation n'est pas systématique (course
     * comptant/B2C vs compte facturé), le reçu (non légal) reste donc
     * toujours disponible pour toute course confirmée, en complément —
     * jamais en remplacement — de generateInvoiceAction()/
     * downloadInvoiceAction() ci-dessous.
     */
    protected function receiptAction(): Action
    {
        return Action::make('receipt')
            ->label('Reçu')
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->visible(fn (VtcRide $record): bool => $record->status === VtcRide::STATUS_CONFIRMED)
            ->url(fn (VtcRide $record): string => route('vtc-rides.receipt', $record))
            ->openUrlInNewTab();
    }

    /**
     * Chantier "facturation légale VTC" (D5, validé) — génération de la
     * facture légale, miroir exact de
     * HasSalesOrderWorkflowActions::generateInvoiceAction() (T23) :
     * visible uniquement pour une course confirmée sans facture déjà
     * émise (confort d'UI, jamais la seule protection — cf.
     * Invoice::generateFromVtcRide(), qui revérifie tout côté serveur).
     * Gardée explicitement par VtcRideResource::canEdit() : émettre un
     * document légal immuable est jugé trop sensible pour reposer sur
     * la seule protection indirecte de l'accès à la page — même
     * principe que côté vente. Un chauffeur, qui peut éditer SES
     * courses en brouillon (canEdit()), n'a jamais accès à cette action
     * de toute façon : elle n'est visible que pour une course confirmée,
     * jamais pour un brouillon.
     */
    protected function generateInvoiceAction(): Action
    {
        return Action::make('generateInvoice')
            ->label('Générer la facture')
            ->icon('heroicon-o-document-text')
            ->color('success')
            ->visible(fn (VtcRide $record): bool => VtcRideResource::canEdit($record)
                && $record->status === VtcRide::STATUS_CONFIRMED
                && ! VtcQuotation::where('vtc_ride_id', $record->id)->exists()
                && ! Invoice::where('vtc_ride_id', $record->id)->exists())
            ->authorize(fn (VtcRide $record): bool => VtcRideResource::canEdit($record))
            ->authorizationNotification()
            ->authorizationMessage("Cette action est réservée aux administrateurs et gestionnaires.")
            ->requiresConfirmation()
            ->action(function (VtcRide $record) {
                try {
                    if (VtcQuotation::where('vtc_ride_id', $record->id)->exists()) {
                        throw new \RuntimeException('Utilisez la facturation depuis le devis.');
                    }
                    $invoice = Invoice::generateFromVtcRide($record);

                    Notification::make()
                        ->title("Facture {$invoice->number} générée")
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title('Génération de facture impossible')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Chantier "facturation légale VTC" (D5/D7, validé) — miroir exact
     * de HasSalesOrderWorkflowActions::downloadInvoiceAction() : visible
     * dès qu'une facture existe pour cette course, ouvre le PDF
     * (réutilisation stricte de la route et du contrôleur T23, agnostique
     * de l'origine de la facture) dans un nouvel onglet.
     */
    protected function downloadInvoiceAction(): Action
    {
        return Action::make('downloadInvoice')
            ->label('Télécharger la facture')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->visible(fn (VtcRide $record): bool => Invoice::where('vtc_ride_id', $record->id)->exists())
            ->url(function (VtcRide $record): ?string {
                $invoice = Invoice::where('vtc_ride_id', $record->id)->first();

                return $invoice ? route('invoices.pdf', $invoice) : null;
            })
            ->openUrlInNewTab();
    }
}
