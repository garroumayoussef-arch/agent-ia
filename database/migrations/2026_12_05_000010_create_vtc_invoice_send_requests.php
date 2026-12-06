<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('vtc_invoice_send_requests', function (Blueprint $table) {
            $table->foreignId('invoice_id')->primary()->constrained('invoices');
            $table->string('status');
            $table->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('vtc_invoice_send_requests'); }
};
