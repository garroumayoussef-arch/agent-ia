<?php

namespace App\Filament\Resources\VtcRides\Pages;

use App\Filament\Resources\VtcRides\VtcRideResource;
use App\Models\Driver;
use Filament\Resources\Pages\CreateRecord;

class CreateVtcRide extends CreateRecord
{
    protected static string $resource = VtcRideResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! auth()->user()->hasAnyRole(['admin', 'manager'])) {
            $data['driver_id'] = Driver::where('user_id', auth()->id())->firstOrFail()->id;
        }

        return $data;
    }
}
