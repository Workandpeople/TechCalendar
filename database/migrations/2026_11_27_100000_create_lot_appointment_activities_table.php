<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lot_appointments', function (Blueprint $table): void {
            $table->foreignId('dossier_operation_id')->nullable()->constrained()->restrictOnDelete();
        });
        Schema::create('lot_appointment_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lot_appointment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('dossier_activity_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->dateTime('recall_at')->nullable()->index();
            $table->timestamps();
            $table->index(['lot_appointment_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lot_appointment_activities');
        Schema::table('lot_appointments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('dossier_operation_id');
        });
    }
};
