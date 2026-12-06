<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('vtc_rides', function (Blueprint $table): void {
            $table->string('customer_name')->nullable();
            $table->string('customer_address')->nullable();
            $table->string('customer_phone')->nullable();
            $table->string('customer_email')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vtc_rides', function (Blueprint $table): void {
            $table->dropColumn(['customer_name', 'customer_address', 'customer_phone', 'customer_email']);
        });
    }
};
