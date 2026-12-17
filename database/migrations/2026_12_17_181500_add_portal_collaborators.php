<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('portal_parent_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->json('portal_allowed_categories')->nullable();
        });
    }

    public function down(): void
    {
        // Never turn a restricted collaborator into a full account on rollback.
        DB::table('users')->whereNotNull('portal_parent_id')->update(['portal_enabled' => false]);
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('portal_parent_id');
            $table->dropColumn('portal_allowed_categories');
        });
    }
};
