<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['external_delegataires', 'services'] as $table) {
            if (! Schema::hasColumn($table, 'global_plus_mapping')) {
                Schema::table($table, fn (Blueprint $table) => $table->json('global_plus_mapping')->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (['external_delegataires', 'services'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropColumn('global_plus_mapping');
            });
        }
    }
};
