<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lots', fn (Blueprint $table) => $table->boolean('client_tracking_enabled')->default(false));
        Schema::table('lot_appointments', function (Blueprint $table): void {
            $table->foreignId('tracking_client_id')->nullable()->constrained('external_delegataires')->nullOnDelete();
            $table->boolean('tracking_access_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('lot_appointments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('tracking_client_id');
            $table->dropColumn('tracking_access_enabled');
        });
        Schema::table('lots', fn (Blueprint $table) => $table->dropColumn('client_tracking_enabled'));
    }
};
