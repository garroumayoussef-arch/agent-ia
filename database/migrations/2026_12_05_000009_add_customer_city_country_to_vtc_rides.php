<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('vtc_rides', function (Blueprint $table) { $table->string('customer_city')->nullable(); $table->string('customer_country')->nullable(); }); }
    public function down(): void { Schema::table('vtc_rides', fn (Blueprint $table) => $table->dropColumn(['customer_city', 'customer_country'])); }
};
