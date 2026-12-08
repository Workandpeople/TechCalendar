<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mymar_follow_up_notes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('source_dossier_id');
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['source_dossier_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mymar_follow_up_notes');
    }
};
