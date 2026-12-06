<?php

namespace Tests\Feature;

use App\Filament\Resources\VtcRides\Pages\ViewVtcRide;
use App\Models\{Driver, User, VtcQuotation, VtcRide};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class VtcDemoRouteTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private runRefreshDatabase; }

    public function refreshDatabase(): void
    {
        $directory = sys_get_temp_dir().'/vtc-test-'.bin2hex(random_bytes(12)).'/vtc-preview-demo';
        if (! mkdir($directory, 0700, true)) {
            throw new \RuntimeException('Impossible de créer la base de test isolée.');
        }
        $database = $directory.'/preview.sqlite';
        if (! touch($database)) {
            throw new \RuntimeException('Impossible de créer le fichier SQLite de test.');
        }
        config(['database.default' => 'sqlite', 'database.connections.sqlite.url' => null, 'database.connections.sqlite.database' => $database]);
        DB::purge('sqlite');
        foreach (range(1, 2) as $attempt) {
            $actual = DB::connection('sqlite')->selectOne('PRAGMA database_list')->file;
            if (realpath($actual) !== realpath($database)) {
                throw new \RuntimeException('La connexion SQLite ne cible pas la base jetable.');
            }
            if ($attempt === 1) DB::purge('sqlite');
        }
        fwrite(STDERR, "VTC test SQLite: {$database}\n");
        $this->runRefreshDatabase();
    }

    public function test_confirmed_simulation_calculates_fare_and_cannot_emit_quote(): void
    {
        $user = User::factory()->create();
        $driver = Driver::create(['name' => 'Driver', 'user_id' => $user->id]);
        $ride = VtcRide::create(['reference' => 'SIMULATION', 'driver_id' => $driver->id, 'pickup_address' => 'Depart', 'destination' => 'Arrivee', 'performed_at' => '2026-12-05 10:00:00']);
        $this->actingAs($user);
        config(['app.env' => 'local']);
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])
            ->call('mountAction', 'calculateDemoRoute')
            ->set('mountedActions.0.data', ['pickup_choice' => 'a', 'destination_choice' => 'b'])
            ->call('callMountedAction')
            ->assertRedirect(route('vtc-quotations.preview', $ride));
        $ride->refresh();
        $this->assertNull($ride->price_ht);
        $this->assertSame(20000, $ride->demo_route['distance_m']);
        try {
            VtcQuotation::issue($ride, []);
            $this->fail('A simulated route must not be issued.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('simulé', $e->getMessage());
        }
        $ride->update(['destination' => 'Nouvelle adresse']);
        $this->assertNull($ride->fresh()->demo_route);
        $this->assertNull($ride->fresh()->price_ht);
    }
}
