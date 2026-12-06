<?php

namespace App\Filament\Resources\VtcRides\Pages;

use App\Filament\Resources\VtcRides\Pages\Concerns\HasVtcRideWorkflowActions;
use App\Filament\Resources\VtcRides\VtcRideResource;
use App\Models\VtcRide;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditVtcRide extends EditRecord
{
    use HasVtcRideWorkflowActions;

    protected static string $resource = VtcRideResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $contact = $this->record->customerContact();
        foreach (['name', 'address', 'city', 'country', 'phone', 'email'] as $field) {
            $data['customer_'.$field] = $contact[$field];
        }
        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! auth()->user()->hasAnyRole(['admin', 'manager'])) {
            $data['driver_id'] = $this->record->driver_id;
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->calculateRoadDistanceAction(),
            $this->calculateDemoRouteAction(),
            $this->createQuotationAction(),
            $this->previewQuotationAction(),
            $this->openQuotationAction(),
            $this->sendQuotationAction(),
            $this->acceptQuotationAction(),
            $this->generateQuotationInvoiceAction(),
            $this->openQuotationInvoiceAction(),
            $this->sendQuotationInvoiceAction(),
            $this->resendQuotationInvoiceAction(),
            $this->confirmRideAction(),
            $this->cancelRideAction(),
            $this->receiptAction(),
            // Chantier "facturation légale VTC" (D5/D8, validés).
            $this->generateInvoiceAction(),
            $this->downloadInvoiceAction(),
            ViewAction::make(),
            DeleteAction::make()
                // Le modèle refuse la suppression d'une course qui
                // n'est plus en brouillon (cf. VtcRide::deleting).
                ->action(function (VtcRide $record) {
                    try {
                        $record->delete();

                        Notification::make()
                            ->title('Course supprimée')
                            ->success()
                            ->send();

                        $this->redirect(static::getResource()::getUrl('index'));
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Suppression impossible')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }
}
