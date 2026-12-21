<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'appointments' => [
            'appointments_active_created_idx' => ['deleted_at', 'created_at', 'created_by'],
            'appointments_active_start_idx' => ['deleted_at', 'starts_at', 'technician_id', 'service_id'],
        ],
        'dossiers' => [
            'dossiers_active_companies_idx' => ['deleted_at', 'client_id', 'delegataire_id'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                // Allow a retry after a partially committed MySQL DDL operation.
                if (! Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $schema) => $schema->index($columns, $name)->inplace()->lock('none'));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach (array_keys($indexes) as $name) {
                Schema::table($table, fn (Blueprint $schema) => $schema->dropIndex($name));
            }
        }
    }
};
