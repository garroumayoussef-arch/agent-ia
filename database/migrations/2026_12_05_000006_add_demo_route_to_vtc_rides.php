<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('vtc_rides', fn (Blueprint $table) => $table->json('demo_route')->nullable());
    }

    public function down(): void
    {
        Schema::table('vtc_rides', fn (Blueprint $table) => $table->dropColumn('demo_route'));
    }
};
