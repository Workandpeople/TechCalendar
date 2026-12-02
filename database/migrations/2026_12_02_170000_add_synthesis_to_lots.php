<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['lots', 'lot_import_previews'] as $table) {
            Schema::table($table, fn (Blueprint $schema) => $schema->json('synthesis')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['lots', 'lot_import_previews'] as $table) {
            Schema::table($table, fn (Blueprint $schema) => $schema->dropColumn('synthesis'));
        }
    }
};
