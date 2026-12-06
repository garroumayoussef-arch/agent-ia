<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->foreignId('vtc_quotation_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->json('vtc_quotation_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('vtc_quotation_id');
            $table->dropColumn('vtc_quotation_snapshot');
        });
    }
};
