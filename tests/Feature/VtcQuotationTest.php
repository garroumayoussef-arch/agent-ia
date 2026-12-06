<?php

namespace Tests\Feature;

use App\Filament\Resources\VtcRides\Pages\ViewVtcRide;
use App\Mail\VtcQuotationMail;
use App\Mail\VtcInvoiceMail;
use App\Models\Invoice;
use App\Models\{CompanySettings, Customer, Driver, FiscalSetting, TaxRate, User, Vehicle, VtcQuotation, VtcRide};
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class VtcQuotationTest extends TestCase
{
    use RefreshDatabase;

    private function ride(User $user, string $reference): VtcRide
    {
        $rate = TaxRate::firstOrCreate(['label' => 'VTC'], ['type' => TaxRate::TYPE_PERCENTAGE, 'rate' => 10]);
        FiscalSetting::updateOrCreate(['activity' => FiscalSetting::ACTIVITY_VTC], ['tax_rate_id' => $rate->id]);
        $driver = Driver::firstOrCreate(['user_id' => $user->id], ['name' => 'Driver', 'is_active' => true]);
        $vehicle = Vehicle::create(['plate_number' => 'AA-'.uniqid().'-BB', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Client', 'email' => 'client@example.test', 'phone' => '0600000000', 'address' => 'Paris']);
        $ride = VtcRide::create(['reference' => $reference, 'driver_id' => $driver->id, 'vehicle_id' => $vehicle->id, 'customer_id' => $customer->id, 'price_ht' => 100, 'destination' => 'Nice', 'performed_at' => '2026-12-05 10:00']);
        $ride->markAsConfirmed();
        return $ride->fresh();
    }

    private function ready(): void
    {
        CompanySettings::current()->update(['legal_name' => 'Magarrou', 'address' => '1 rue', 'postal_code' => '75000', 'city' => 'Paris', 'country' => 'France', 'siren' => '111222333', 'vat_regime' => 'standard', 'vat_number' => 'FR11111222333']);
    }

    private function contact(): array
    {
        return ['name' => 'Client Example', 'address' => '1 rue fictive', 'city' => 'Paris', 'country' => 'France', 'phone' => '0600000000', 'email' => 'client@example.test'];
    }

    public function test_sequence_double_tap_and_snapshot(): void
    {
        $this->ready();
        $user = User::factory()->create();
        $ride = $this->ride($user, 'RIDE-1');
        $quote = VtcQuotation::issue($ride, $this->contact());
        $this->assertSame('DEV-0001', $quote->number);
        $this->assertSame($quote->id, VtcQuotation::issue($ride, $this->contact())->id);
        $ride->customer->update(['name' => 'Changed']);
        $this->assertSame('Client Example', $quote->fresh()->snapshot['name']);
        $this->assertSame('Nice', $quote->snapshot['destination']);
        $this->assertSame('110.00', $quote->snapshot['total_ttc']);
        $this->assertSame('DEV-0002', VtcQuotation::issue($this->ride($user, 'RIDE-2'), $this->contact())->number);
        $this->assertSame('DEV-0003', VtcQuotation::issue($this->ride($user, 'RIDE-3'), $this->contact())->number);
        $this->assertDatabaseCount('vtc_quotations', 3);
    }

    public function test_pdf_access_and_send_are_scoped_to_owner(): void
    {
        $this->seed(RoleSeeder::class);
        $this->ready();
        Mail::fake();
        $owner = User::factory()->create();
        $ride = $this->ride($owner, 'RIDE-3');
        $quote = VtcQuotation::issue($ride, $this->contact());
        $this->actingAs($owner)->get(route('vtc-quotations.pdf', $quote))->assertOk();
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])->call('mountAction', 'sendQuotation')->call('callMountedAction');
        Mail::assertQueued(VtcQuotationMail::class);
        $other = User::factory()->create();
        $this->ride($other, 'RIDE-4');
        $this->actingAs($other)->get(route('vtc-quotations.pdf', $quote))->assertNotFound();
        $this->get(route('vtc-quotations.preview', $ride))->assertNotFound();
        $this->get(\App\Filament\Resources\VtcRides\VtcRideResource::getUrl('view', ['record' => $ride]))->assertNotFound();
    }

    public function test_incomplete_company_blocks_issue_and_queued_mail_render(): void
    {
        $user = User::factory()->create();
        $ride = $this->ride($user, 'RIDE-5');
        $this->actingAs($user)->get(route('vtc-quotations.preview', $ride))->assertOk();
        try { VtcQuotation::issue($ride, $this->contact()); $this->fail('Issue should fail'); } catch (\Exception $e) { $this->assertStringContainsString('incompl', $e->getMessage()); }
        $this->assertDatabaseCount('vtc_quotations', 0);
        $this->assertDatabaseCount('vtc_document_sequences', 0);
        $this->ready();
        $quote = VtcQuotation::issue($ride, $this->contact());
        CompanySettings::current()->update(['siren' => null]);
        $this->expectException(\Exception::class);
        (new VtcQuotationMail($quote))->content();
    }

    public function test_driver_creates_via_action_and_incomplete_company_blocks_send(): void
    {
        $this->seed(RoleSeeder::class);
        $this->ready();
        Mail::fake();
        $user = User::factory()->create();
        $ride = $this->ride($user, 'RIDE-6');
        $this->actingAs($user);
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])
            ->call('mountAction', 'createQuotation')
            ->set('mountedActions.0.data', $this->contact())
            ->call('callMountedAction');
        $this->assertDatabaseHas('vtc_quotations', ['vtc_ride_id' => $ride->id, 'number' => 'DEV-0001']);
        CompanySettings::current()->update(['siren' => null]);
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])
            ->call('mountAction', 'sendQuotation')->call('callMountedAction');
        Mail::assertNothingQueued();
        $html = view('vtc-quotations.pdf', ['snapshot' => ['seller' => []], 'number' => null, 'test' => true])->render();
        $this->assertStringContainsString('TEST', $html);
    }

    public function test_action_redirects_to_test_preview_without_reserving_number(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $ride = $this->ride($user, 'RIDE-7');
        $this->actingAs($user);
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])
            ->call('mountAction', 'createQuotation')
            ->set('mountedActions.0.data', $this->contact())
            ->call('callMountedAction')
            ->assertRedirect(route('vtc-quotations.preview', $ride));
        $this->assertDatabaseCount('vtc_quotations', 0);
        $this->assertDatabaseCount('vtc_document_sequences', 0);
        $this->assertSame('Client Example', session('vtc_quote_preview.'.$ride->id.'.name'));
    }

    public function test_invoice_conversion_reuses_snapshot_and_returns_same_invoice(): void
    {
        $this->ready();
        Mail::fake();
        $user = User::factory()->create();
        $ride = $this->ride($user, 'INVOICE-1');
        $quote = VtcQuotation::issue($ride, $this->contact());
        $ride->customer->update(['name' => 'Changed', 'email' => 'changed@example.test']);
        $quote->accept();
        $invoice = Invoice::generateFromVtcQuotation($quote);
        $this->assertSame('FAC-0001', $invoice->number);
        $this->assertSame($invoice->id, Invoice::generateFromVtcQuotation($quote)->id);
        $this->assertSame('Client Example', $invoice->customer_name);
        $this->assertSame('client@example.test', $invoice->vtc_quotation_snapshot['email']);
        $this->assertSame('Nice', $invoice->vtc_quotation_snapshot['destination']);
        $this->assertSame('110.00', $invoice->total_ttc);
        $this->assertSame('10.00', $invoice->lines()->firstOrFail()->tax_amount);
        $this->assertDatabaseCount('invoices', 1);
        Mail::assertNothingQueued();
        $otherQuote = VtcQuotation::issue($this->ride($user, 'INVOICE-NEXT'), $this->contact());
        $otherQuote->accept();
        $this->assertSame('FAC-0002', Invoice::generateFromVtcQuotation($otherQuote)->number);
        $thirdQuote = VtcQuotation::issue($this->ride($user, 'INVOICE-THIRD'), $this->contact());
        $thirdQuote->accept();
        $this->assertSame('FAC-0003', Invoice::generateFromVtcQuotation($thirdQuote)->number);
    }

    public function test_invoice_actions_permissions_and_incomplete_company(): void
    {
        $this->seed(RoleSeeder::class);
        $this->ready();
        Mail::fake();
        $owner = User::factory()->create();
        $ride = $this->ride($owner, 'INVOICE-2');
        $quote = VtcQuotation::issue($ride, $this->contact());
        $this->actingAs($owner);
        $quote->accept();
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])
            ->call('mountAction', 'generateQuotationInvoice')->call('callMountedAction');
        $invoice = Invoice::where('vtc_ride_id', $ride->id)->firstOrFail();
        $this->get(route('vtc-invoices.pdf', $invoice))->assertOk();
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])
            ->call('mountAction', 'sendQuotationInvoice')->call('callMountedAction');
        Mail::assertSent(VtcInvoiceMail::class);
        $other = User::factory()->create();
        $this->ride($other, 'INVOICE-OTHER');
        $this->actingAs($other)->get(route('vtc-invoices.pdf', $invoice))->assertNotFound();
        $this->get(route('vtc-invoices.preview', $quote))->assertNotFound();
        CompanySettings::current()->update(['siren' => null]);
        $this->expectException(\Exception::class);
        (new VtcInvoiceMail($invoice))->content();
    }

    public function test_incomplete_company_previews_invoice_without_number(): void
    {
        $this->seed(RoleSeeder::class);
        $this->ready();
        $owner = User::factory()->create();
        $ride = $this->ride($owner, 'INVOICE-3');
        $quote = VtcQuotation::issue($ride, $this->contact());
        $quote->accept();
        CompanySettings::current()->update(['siren' => null]);
        $this->actingAs($owner);
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])
            ->call('mountAction', 'generateQuotationInvoice')
            ->assertRedirect(route('vtc-invoices.preview', $quote));
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseMissing('vtc_document_sequences', ['series' => 'FAC']);
    }

    public function test_historical_vtc_invoice_is_not_duplicated_or_exposed_to_driver(): void
    {
        $this->seed(RoleSeeder::class);
        $this->ready();
        Mail::fake();
        $owner = User::factory()->create();
        $ride = $this->ride($owner, 'INVOICE-LEGACY');
        $legacy = Invoice::generateFromVtcRide($ride);
        $quote = VtcQuotation::issue($ride, $this->contact());
        $this->assertSame($legacy->id, Invoice::generateFromVtcQuotation($quote)->id);
        $this->assertStringStartsWith('FV-', $legacy->number);
        $this->actingAs($owner)->get(route('invoices.pdf', $legacy))->assertNotFound();
        $this->get(route('vtc-invoices.pdf', $legacy))->assertNotFound();
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseMissing('vtc_document_sequences', ['series' => 'FAC']);
    }

    public function test_invoice_conversion_propagates_unrelated_database_errors(): void
    {
        $this->ready();
        $ride = $this->ride(User::factory()->create(), 'INVOICE-DB-ERROR');
        $quote = VtcQuotation::issue($ride, $this->contact());
        $quote->accept();
        \Illuminate\Support\Facades\Schema::drop('vtc_document_sequences');
        $this->expectException(\Illuminate\Database\QueryException::class);
        Invoice::generateFromVtcQuotation($quote);
    }

    public function test_quotation_prefills_stored_ride_contact_and_invoice_keeps_it(): void
    {
        $this->seed(RoleSeeder::class);
        $this->ready();
        $user = User::factory()->create();
        $ride = $this->ride($user, 'INVOICE-CONTACT');
        $ride->update(['customer_name' => 'Alice Demo', 'customer_address' => '1 rue Cliente', 'customer_city' => 'Paris', 'customer_country' => 'France', 'customer_phone' => '0600000000', 'customer_email' => 'alice@example.test']);
        $this->actingAs($user);
        $component = Livewire::test(ViewVtcRide::class, ['record' => $ride->id])->call('mountAction', 'createQuotation');
        $this->assertSame(['name' => 'Alice Demo', 'address' => '1 rue Cliente', 'city' => 'Paris', 'country' => 'France', 'phone' => '0600000000', 'email' => 'alice@example.test'], $component->get('mountedActions.0.data'));
        $component->call('callMountedAction');
        $quote = VtcQuotation::where('vtc_ride_id', $ride->id)->firstOrFail();
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])->assertActionVisible('acceptQuotation')->assertActionHidden('generateQuotationInvoice');
        $ride->update(['customer_name' => 'Changed after quote', 'customer_email' => 'changed@example.test']);
        $quote->accept();
        $invoice = Invoice::generateFromVtcQuotation($quote);
        foreach (['name' => 'Alice Demo', 'address' => '1 rue Cliente', 'city' => 'Paris', 'country' => 'France', 'phone' => '0600000000', 'email' => 'alice@example.test'] as $field => $value) {
            $this->assertSame($value, $quote->snapshot[$field]);
            $this->assertSame($value, $invoice->vtc_quotation_snapshot[$field]);
        }
    }

    public function test_quotation_reports_each_missing_customer_field(): void
    {
        $this->ready();
        $ride = $this->ride(User::factory()->create(), 'INVOICE-MISSING');
        try {
            VtcQuotation::issue($ride, []);
            $this->fail('Missing contact should be rejected');
        } catch (\DomainException $e) {
            foreach (['nom complet', 'adresse du client', 'téléphone', 'e-mail'] as $field) $this->assertStringContainsString($field, $e->getMessage());
        }
    }
    public function test_driver_accepts_before_invoice_and_reopens_same_invoice(): void
    {
        $this->seed(RoleSeeder::class);
        $this->ready();
        $owner = User::factory()->create();
        $ride = $this->ride($owner, 'DEMO-WORKFLOW');
        $this->actingAs($owner);
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])
            ->call('mountAction', 'createQuotation')->set('mountedActions.0.data', $this->contact())->call('callMountedAction');
        $quote = VtcQuotation::where('vtc_ride_id', $ride->id)->firstOrFail();
        try { Invoice::generateFromVtcQuotation($quote); $this->fail('Acceptance required'); } catch (\DomainException $e) { $this->assertFalse($quote->isAccepted()); }
        $page = Livewire::test(ViewVtcRide::class, ['record' => $ride->id]);
        $page->call('mountAction', 'acceptQuotation')->call('callMountedAction')->assertActionVisible('generateQuotationInvoice');
        $this->assertTrue($quote->isAccepted());
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])->assertActionVisible('generateQuotationInvoice')->assertActionHidden('acceptQuotation');
        $pdf = $this->get(route('vtc-quotations.pdf', $quote))->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])->call('mountAction', 'generateQuotationInvoice')->call('callMountedAction');
        $invoice = Invoice::where('vtc_ride_id', $ride->id)->firstOrFail();
        $this->assertStringStartsWith('%PDF-', $this->get(route('vtc-invoices.pdf', $invoice))->assertOk()->getContent());
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])->call('mountAction', 'generateQuotationInvoice')->assertRedirect(route('vtc-invoices.pdf', $invoice));
        $this->assertSame($quote->snapshot, $invoice->vtc_quotation_snapshot);
        $this->assertDatabaseCount('invoices', 1);
        $html = view('vtc-quotations.pdf', ['snapshot' => $quote->snapshot, 'number' => $quote->number, 'test' => false])->render();
        $this->assertStringContainsString('Distance indisponible / Distance unavailable', $html);
        $this->assertStringContainsString('Référence de course / Ride reference', $html);
        $this->assertStringContainsString('DEV-0001', $html);
        $invoiceHtml = view('vtc-quotations.pdf', ['snapshot' => $invoice->vtc_quotation_snapshot, 'number' => $invoice->number, 'test' => false, 'invoice' => $invoice, 'title' => 'Facture / Invoice'])->render();
        $this->assertStringContainsString('FAC-0001', $invoiceHtml);
        $this->assertStringContainsString('DEV-0001', $invoiceHtml);
        $this->assertSame(1, substr_count($html, '+33 6 69 60 80 46'));
    }

    public function test_road_distance_is_frozen_in_both_document_snapshots(): void
    {
        $this->ready();
        $ride = $this->ride(User::factory()->create(), 'VTC-DISTANCE');
        \Illuminate\Support\Facades\DB::table('vtc_rides')->where('id', $ride->id)->update(['road_distance_m' => 17234]);
        $quote = VtcQuotation::issue($ride->fresh(), $this->contact());
        \Illuminate\Support\Facades\DB::table('vtc_rides')->where('id', $ride->id)->update(['road_distance_m' => 22222]);
        $quote->accept();
        $invoice = Invoice::generateFromVtcQuotation($quote);
        $this->assertSame(17234, $quote->snapshot['road_distance_m']);
        $this->assertSame(17234, $invoice->vtc_quotation_snapshot['road_distance_m']);
        $html = view('vtc-quotations.pdf', ['snapshot' => $quote->snapshot, 'number' => $quote->number, 'test' => false])->render();
        $this->assertStringContainsString('17,2 km', $html);
        $this->assertStringNotContainsString('22,2 km', $html);
    }

    public function test_receipt_and_documents_use_ride_contact_without_a_customer_record(): void
    {
        $this->seed(RoleSeeder::class);
        $this->ready();
        $user = User::factory()->create();
        $ride = $this->ride($user, 'VTC-20261205-TDJL');
        \Illuminate\Support\Facades\DB::table('vtc_rides')->where('id', $ride->id)->update([
            'customer_id' => null, 'customer_name' => 'Alice Martin', 'customer_address' => '7 rue Fictive',
            'customer_city' => 'Paris', 'customer_country' => 'France', 'customer_email' => 'alice@example.test', 'customer_phone' => '0600000000',
        ]);
        $ride = $ride->fresh();
        $this->actingAs($user);
        $receipt = $this->get(route('vtc-rides.receipt', $ride))->assertOk();
        foreach (['MAGARROU', 'Alice Martin', '7 rue Fictive', 'Paris', 'France', 'alice@example.test', '0600000000'] as $value) $receipt->assertSee($value);
        $receipt->assertDontSee('<h1>Laravel</h1>', false);
        $page = Livewire::test(ViewVtcRide::class, ['record' => $ride->id])->call('mountAction', 'createQuotation');
        $this->assertSame($ride->customerContact(), $page->get('mountedActions.0.data'));
        $page->call('callMountedAction');
        $quote = VtcQuotation::where('vtc_ride_id', $ride->id)->firstOrFail();
        $page = Livewire::test(ViewVtcRide::class, ['record' => $ride->id]);
        $page->call('mountAction', 'acceptQuotation')->call('callMountedAction')->assertActionVisible('generateQuotationInvoice');
        $page->call('mountAction', 'generateQuotationInvoice');
        $invoice = Invoice::where('vtc_ride_id', $ride->id)->firstOrFail();
        Livewire::test(ViewVtcRide::class, ['record' => $ride->id])->call('mountAction', 'generateQuotationInvoice')->assertRedirect(route('vtc-invoices.pdf', $invoice));
        $this->assertDatabaseCount('invoices', 1);
        $this->assertSame('DEV-0001', $quote->number);
        $this->assertSame('FAC-0001', $invoice->number);
        foreach ([$quote->snapshot, $invoice->vtc_quotation_snapshot] as $snapshot) {
            $html = view('vtc-quotations.pdf', ['snapshot' => $snapshot, 'number' => $quote->number, 'test' => false])->render();
            foreach (['Alice Martin', '7 rue Fictive', 'Paris', 'France', 'alice@example.test', '0600000000', 'VTC-20261205-TDJL'] as $value) $this->assertStringContainsString($value, $html);
        }
        $this->assertStringStartsWith('%PDF-', $this->get(route('vtc-quotations.pdf', $quote))->assertOk()->getContent());
        $this->assertStringStartsWith('%PDF-', $this->get(route('vtc-invoices.pdf', $invoice))->assertOk()->getContent());
    }

    public function test_legacy_quote_missing_city_and_country_cannot_issue_invoice(): void
    {
        $this->ready();
        $quote = VtcQuotation::issue($this->ride(User::factory()->create(), 'OLD-QUOTE'), $this->contact());
        $snapshot = $quote->snapshot;
        unset($snapshot['city'], $snapshot['country']);
        \Illuminate\Support\Facades\DB::table('vtc_quotations')->where('id', $quote->id)->update(['snapshot' => json_encode($snapshot)]);
        $quote = $quote->fresh();
        $quote->accept();
        try { Invoice::generateFromVtcQuotation($quote); $this->fail('Missing fields must block invoice'); }
        catch (\DomainException $e) { $this->assertStringContainsString('ville, pays', $e->getMessage()); }
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseMissing('vtc_document_sequences', ['series' => 'FAC']);
    }

    public function test_invoice_double_click_is_logged_once_and_confirmed_resend_adds_one(): void
    {
        $this->seed(RoleSeeder::class);
        $this->ready();
        $logFile = tempnam(sys_get_temp_dir(), 'vtc-mail-');
        config(['queue.default' => 'sync', 'mail.default' => 'log', 'logging.default' => 'single', 'logging.channels.single.path' => $logFile, 'logging.channels.single.level' => 'debug']);
        \Illuminate\Support\Facades\Log::forgetChannel('single');
        Mail::purge('log');
        try {
            $user = User::factory()->create();
            $ride = $this->ride($user, 'SEND-TEST');
            $this->actingAs($user);
            $quote = VtcQuotation::issue($ride, $this->contact());
            $quote->accept();
            $invoice = Invoice::generateFromVtcQuotation($quote);
            $page = Livewire::test(ViewVtcRide::class, ['record' => $ride->id]);
            $page->assertActionVisible('sendQuotationInvoice')->assertActionHidden('resendQuotationInvoice');
            $page->call('mountAction', 'sendQuotationInvoice');
            \Filament\Notifications\Notification::assertNotified('Envoi de test enregistré dans le journal');
            $this->assertSame('already_requested', app(\App\Services\VtcInvoiceSender::class)->send($invoice));
            $this->assertSame(1, substr_count(file_get_contents($logFile), 'Subject: Facture / Invoice FAC-0001'));
            $this->assertStringContainsString('filename=FAC-0001.pdf', file_get_contents($logFile));
            $page = Livewire::test(ViewVtcRide::class, ['record' => $ride->id]);
            $page->assertActionHidden('sendQuotationInvoice')->assertActionVisible('resendQuotationInvoice');
            $page->call('mountAction', 'resendQuotationInvoice');
            $this->assertSame(1, substr_count(file_get_contents($logFile), 'Subject: Facture / Invoice FAC-0001'));
            $page->call('callMountedAction');
            $this->assertSame(2, substr_count(file_get_contents($logFile), 'Subject: Facture / Invoice FAC-0001'));
            $this->assertDatabaseCount('vtc_invoice_send_requests', 1);
        } finally {
            @unlink($logFile);
        }
    }
}
