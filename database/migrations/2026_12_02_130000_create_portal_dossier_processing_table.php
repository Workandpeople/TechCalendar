<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_dossier_processing', function (Blueprint $table): void {
            $table->foreignId('organisation_id')->constrained('external_delegataires')->cascadeOnDelete();
            $table->foreignId('dossier_id')->index()->constrained()->cascadeOnDelete();
            $table->timestamp('processed_at');
            $table->primary(['organisation_id', 'dossier_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_dossier_processing');
    }
};
