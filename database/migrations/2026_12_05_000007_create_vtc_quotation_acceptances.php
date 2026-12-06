<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('vtc_quotation_acceptances', function (Blueprint $table) {
            $table->foreignId('vtc_quotation_id')->primary()->constrained('vtc_quotations');
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->timestamp('accepted_at');
        });
    }
    public function down(): void { Schema::dropIfExists('vtc_quotation_acceptances'); }
};
