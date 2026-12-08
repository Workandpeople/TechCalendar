<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mymar_confirmation_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('source_rdv_id');
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('template_id');
            $table->char('fingerprint', 64)->unique();
            $table->string('state', 20);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mymar_confirmation_deliveries');
    }
};
