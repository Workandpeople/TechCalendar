<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dossier_operations', fn (Blueprint $table) => $table->json('global_plus_export')->nullable());
    }

    public function down(): void
    {
        Schema::table('dossier_operations', fn (Blueprint $table) => $table->dropColumn('global_plus_export'));
    }
};
