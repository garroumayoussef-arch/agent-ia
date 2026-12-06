<?php

namespace App\Services;

use App\Mail\VtcInvoiceMail;
use App\Models\CompanySettings;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class VtcInvoiceSender
{
    public function send(Invoice $invoice, bool $resend = false): string
    {
        CompanySettings::current()->assertReadyForInvoicing();
        if (! $invoice->vtc_quotation_id || blank($invoice->vtc_quotation_snapshot['email'] ?? null)) {
            throw new \DomainException('La facture ou son adresse e-mail est indisponible.');
        }
        $connection = config('queue.default');
        $driver = config("queue.connections.{$connection}.driver");
        if (! in_array($driver, ['sync', 'database', 'redis', 'sqs', 'beanstalkd'], true)) {
            throw new \DomainException('La file configurée ne permet pas de confirmer la mise en attente.');
        }
        if ($driver !== 'sync' && DB::transactionLevel() > 0) {
            throw new \DomainException('La demande doit être enregistrée hors transaction avant sa mise en file.');
        }

        if (! $resend) {
            $created = DB::table('vtc_invoice_send_requests')->insertOrIgnore([
                'invoice_id' => $invoice->id, 'status' => 'processing', 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $created) return 'already_requested';
        } else {
            $request = DB::table('vtc_invoice_send_requests')->where('invoice_id', $invoice->id)->first();
            if (! $request || $request->status === 'processing') {
                throw new \DomainException('Le premier envoi doit être enregistré avant un renvoi.');
            }
        }

        try {
            $mail = Mail::to($invoice->vtc_quotation_snapshot['email']);
            if ($driver === 'sync') {
                $mail->sendNow(new VtcInvoiceMail($invoice));
                $result = config('mail.default') === 'log' ? 'logged' : 'sent';
            } else {
                if ($mail->queue(new VtcInvoiceMail($invoice)) === null) {
                    throw new \RuntimeException('La mise en file n’a pas été confirmée.');
                }
                $result = 'queued';
            }
        } catch (\Throwable $e) {
            // The transport may have accepted the message before reporting an error.
            // Keep the claim so a retry requires an explicit confirmed resend.
            if (! $resend) DB::table('vtc_invoice_send_requests')->where('invoice_id', $invoice->id)->update(['status' => 'unknown', 'updated_at' => now()]);
            throw $e;
        }

        if (! $resend) DB::table('vtc_invoice_send_requests')->where('invoice_id', $invoice->id)->update(['status' => $result, 'updated_at' => now()]);
        return $result;
    }
}
