<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lots', fn (Blueprint $table) => $table->date('expected_delivery_on')->nullable());

        Schema::create('lot_appointment_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lot_id')->constrained()->cascadeOnDelete();
            $table->foreignId('delegataire_id')->nullable()->constrained('external_delegataires')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('requested_starts_at')->nullable();
            $table->string('kind', 16);
            $table->text('reason');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['reviewed_at', 'id']);
            $table->index(['lot_id', 'delegataire_id', 'kind', 'appointment_id', 'reviewed_at'], 'lot_appointment_request_match');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lot_appointment_requests');
        Schema::table('lots', fn (Blueprint $table) => $table->dropColumn('expected_delivery_on'));
    }
};
