<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('vtc_document_sequences', function (Blueprint $table): void {
            $table->string('series')->primary();
            $table->unsignedBigInteger('last_number')->default(0);
        });
        Schema::create('vtc_quotations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vtc_ride_id')->unique()->constrained()->restrictOnDelete();
            $table->string('number')->unique();
            $table->json('snapshot');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vtc_quotations');
        Schema::dropIfExists('vtc_document_sequences');
    }
};
