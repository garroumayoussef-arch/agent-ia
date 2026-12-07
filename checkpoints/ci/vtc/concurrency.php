<?php
require __DIR__.'/guard.php';
use App\Models\{CompanySettings, Customer, Driver, FiscalSetting, Invoice, TaxRate, User, Vehicle, VtcQuotation, VtcRide};
use Illuminate\Support\Facades\DB;
$mode=$argv[1]??''; $root=getenv('VTC_WORK_DIR'); if (!$root || !is_dir($root)) throw new RuntimeException('Workspace absent');
if ($mode==='setup') {
 CompanySettings::current()->update(['legal_name'=>'VTC Test','legal_form'=>'SASU','address'=>'1 rue fictive','postal_code'=>'75000','city'=>'Paris','country'=>'France','siren'=>'111222333','siret'=>'11122233300010','rcs_city'=>'Paris','vat_regime'=>'standard','vat_number'=>'FR11111222333']);
 $u=User::create(['name'=>'Chauffeur fictif','email'=>'driver@example.test','password'=>bin2hex(random_bytes(24))]);
 $d=Driver::create(['name'=>'Chauffeur fictif','user_id'=>$u->id,'is_active'=>true]); $v=Vehicle::create(['plate_number'=>'TE-123-ST','is_active'=>true]);
 $t=TaxRate::firstOrCreate(['label'=>'VTC test'],['type'=>TaxRate::TYPE_PERCENTAGE,'rate'=>10,'is_active'=>true]); FiscalSetting::updateOrCreate(['activity'=>FiscalSetting::ACTIVITY_VTC],['tax_rate_id'=>$t->id]);
 $c=Customer::create(['name'=>'Client fictif','email'=>'client@example.test','phone'=>'0600000000','address'=>'1 rue fictive']);
 $r=VtcRide::create(['reference'=>'PG-CONCURRENCE-VTC','driver_id'=>$d->id,'vehicle_id'=>$v->id,'customer_id'=>$c->id,'price_ht'=>100,'destination'=>'Nice','performed_at'=>'2026-12-10 10:00']); $r->markAsConfirmed();
 $q=VtcQuotation::issue($r->fresh(),['name'=>'Client fictif','address'=>'1 rue fictive','city'=>'Paris','country'=>'France','phone'=>'0600000000','email'=>'client@example.test']); $q->accept(); file_put_contents($root.'/fixture.json',json_encode(['ride'=>$r->id,'quote'=>$q->id])); echo 'fixture='.json_encode(['ride'=>$r->id,'quote'=>$q->id]).PHP_EOL; exit;
}
$fx=json_decode(file_get_contents($root.'/fixture.json'),true); $worker=$argv[2]??'';
if (in_array($mode,['invoice','send'],true)) {
 file_put_contents("$root/$mode-$worker.ready",'ready'); $deadline=microtime(true)+45; while(!is_file("$root/$mode.go")) { if(microtime(true)>$deadline) throw new RuntimeException('barrier timeout'); usleep(10000); }
 if ($mode==='invoice') { $i=Invoice::generateFromVtcQuotation(VtcQuotation::findOrFail($fx['quote'])); echo 'RESULT='.json_encode(['invoice_id'=>$i->id,'number'=>$i->number]).PHP_EOL; }
 else { config(['logging.default'=>'single','logging.channels.single.path'=>"$root/mail-concurrency.log",'logging.channels.single.level'=>'debug']); Illuminate\Support\Facades\Log::forgetChannel('single'); Illuminate\Support\Facades\Mail::purge('log'); $i=Invoice::where('vtc_ride_id',$fx['ride'])->firstOrFail(); echo 'RESULT='.json_encode(['result'=>app(App\Services\VtcInvoiceSender::class)->send($i)]).PHP_EOL; } exit;
}
if ($mode==='resend') { config(['logging.default'=>'single','logging.channels.single.path'=>"$root/mail-concurrency.log",'logging.channels.single.level'=>'debug']); Illuminate\Support\Facades\Log::forgetChannel('single'); Illuminate\Support\Facades\Mail::purge('log'); $i=Invoice::where('vtc_ride_id',$fx['ride'])->firstOrFail(); echo 'RESEND='.app(App\Services\VtcInvoiceSender::class)->send($i,true).PHP_EOL; exit; }
if ($mode==='count') { $invoices=Invoice::where('vtc_ride_id',$fx['ride'])->get(['id','number']); $seq=DB::table('vtc_document_sequences')->where('series','FAC')->value('last_number'); $subject='Subject: Facture / Invoice '.$invoices->first()->number; $log=is_file("$root/mail-concurrency.log")?file_get_contents("$root/mail-concurrency.log"):''; echo json_encode(['invoices'=>$invoices->toArray(),'FAC_sequence'=>$seq,'requests'=>DB::table('vtc_invoice_send_requests')->where('invoice_id',$invoices->first()->id)->get()->toArray(),'messages'=>substr_count($log,$subject)]).PHP_EOL; }
