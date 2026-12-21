<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
        });
        Schema::table('lot_appointments', fn (Blueprint $table) => $table->date('engagement_date')->nullable());
    }

    public function down(): void
    {
        Schema::table('lot_appointments', fn (Blueprint $table) => $table->dropColumn('engagement_date'));
        Schema::table('services', fn (Blueprint $table) => $table->dropColumn(['valid_from', 'valid_until']));
    }
};
