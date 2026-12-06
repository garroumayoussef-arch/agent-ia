<?php

namespace Tests\Feature;

use App\Filament\Resources\VtcRides\Pages\CreateVtcRide;
use App\Filament\Resources\VtcRides\Pages\EditVtcRide;
use App\Filament\Resources\VtcRides\VtcRideResource;
use App\Models\Driver;
use App\Models\Customer;
use App\Models\FiscalSetting;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VtcRide;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class VtcDriverCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_chauffeur_creates_own_ride_even_with_forged_driver_and_tax_is_reused(): void
    {
        $this->seed(RoleSeeder::class);
        Role::findOrCreate('chauffeur', 'web');
        $user = User::factory()->create()->assignRole('chauffeur');
        $own = Driver::create(['name' => 'Own', 'user_id' => $user->id, 'is_active' => true]);
        $other = Driver::create(['name' => 'Other']);
        $vehicle = Vehicle::create(['plate_number' => 'AA-123-BB', 'is_active' => true]);
        $rate = TaxRate::create(['label' => 'VTC', 'type' => TaxRate::TYPE_PERCENTAGE, 'rate' => 10]);
        FiscalSetting::create(['activity' => FiscalSetting::ACTIVITY_VTC, 'tax_rate_id' => $rate->id]);
        $this->actingAs($user);

        $this->get(VtcRideResource::getUrl('create'))->assertSuccessful();
        Livewire::test(CreateVtcRide::class)
            ->fillForm(['reference' => 'VTC-DRIVER-1', 'driver_id' => $other->id, 'vehicle_id' => $vehicle->id, 'destination' => 'Nice', 'price_ht' => 100])
            ->call('create')
            ->assertHasNoFormErrors();

        $ride = VtcRide::where('reference', 'VTC-DRIVER-1')->firstOrFail();
        $this->assertSame($own->id, $ride->driver_id);
        $this->assertSame('Nice', $ride->destination);
        $this->assertSame('110.00', $ride->total_ttc);
        $ride->markAsConfirmed();
        $this->assertSame(VtcRide::STATUS_CONFIRMED, $ride->fresh()->status);
    }

    public function test_chauffeur_cannot_reassign_or_access_another_drivers_ride(): void
    {
        $this->seed(RoleSeeder::class);
        Role::findOrCreate('chauffeur', 'web');
        $user = User::factory()->create()->assignRole('chauffeur');
        $own = Driver::create(['name' => 'Own', 'user_id' => $user->id]);
        $other = Driver::create(['name' => 'Other']);
        $ride = VtcRide::create(['reference' => 'VTC-OWN', 'driver_id' => $own->id]);
        $otherRide = VtcRide::create(['reference' => 'VTC-OTHER', 'driver_id' => $other->id]);
        $this->actingAs($user);

        Livewire::test(EditVtcRide::class, ['record' => $ride->id])
            ->fillForm(['driver_id' => $other->id, 'destination' => 'Paris'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame($own->id, $ride->fresh()->driver_id);
        $this->assertSame('Paris', $ride->fresh()->destination);
        $this->get(VtcRideResource::getUrl('view', ['record' => $otherRide]))->assertNotFound();
        $this->get(VtcRideResource::getUrl('edit', ['record' => $otherRide]))->assertNotFound();
        $this->get(VtcRideResource::getUrl('index'))->assertDontSeeText('VTC-OTHER');
    }

    public function test_user_without_driver_cannot_create(): void
    {
        $this->seed(RoleSeeder::class);
        Role::findOrCreate('chauffeur', 'web');
        $this->actingAs(User::factory()->create()->assignRole('chauffeur'));
        $this->get(VtcRideResource::getUrl('create'))->assertForbidden();
    }

    public function test_customer_contact_is_saved_and_restored_separately_from_destination(): void
    {
        $user = User::factory()->create();
        $driver = Driver::create(['name' => 'Driver', 'user_id' => $user->id]);
        $this->actingAs($user);
        $contact = ['customer_name' => 'Alice Demo', 'customer_address' => '1 rue Cliente', 'customer_phone' => '0600000000', 'customer_email' => 'alice@example.test'];
        Livewire::test(CreateVtcRide::class)->fillForm(['reference' => 'CONTACT-1', 'pickup_address' => 'Place de la Republique', 'destination' => 'Gare de Lyon'] + $contact)->call('create')->assertHasNoFormErrors();
        $ride = VtcRide::where('reference', 'CONTACT-1')->firstOrFail();
        $this->assertSame($driver->id, $ride->driver_id);
        Livewire::test(EditVtcRide::class, ['record' => $ride->id])->assertFormSet($contact + ['pickup_address' => 'Place de la Republique', 'destination' => 'Gare de Lyon']);
        $this->assertSame('1 rue Cliente', $ride->customerContact()['address']);
        Livewire::test(CreateVtcRide::class)->fillForm(['reference' => 'CONTACT-INCOMPLETE'])->call('create')->assertHasNoFormErrors();
    }

    public function test_existing_related_customer_is_used_as_fallback(): void
    {
        $user = User::factory()->create();
        $driver = Driver::create(['name' => 'Driver', 'user_id' => $user->id]);
        $customer = Customer::create(['name' => 'Client lie', 'address' => '2 rue Test', 'phone' => '0611111111', 'email' => 'client@example.test']);
        $ride = VtcRide::create(['reference' => 'CONTACT-RELATED', 'driver_id' => $driver->id, 'customer_id' => $customer->id]);
        $this->actingAs($user);
        Livewire::test(EditVtcRide::class, ['record' => $ride->id])->assertFormSet(['customer_name' => 'Client lie', 'customer_address' => '2 rue Test', 'customer_phone' => '0611111111', 'customer_email' => 'client@example.test']);
    }
}
