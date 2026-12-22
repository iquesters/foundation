<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Database\SchemaHardening;
use Iquesters\Foundation\Services\Entity\EntitySchemaResolver;

/**
 * The tables made in the entity builder, and their metas: an earlier version gave created_by,
 * updated_by and deleted_by a foreign key to users, where 0 (the system, Support\Author) can't be saved.
 */
return new class extends Migration
{
    public function up(): void
    {
        array_map(SchemaHardening::authors(...), $this->tables());
    }

    public function down(): void
    {
        array_map(SchemaHardening::authorsBack(...), $this->tables());
    }

    /** @return list<string> */
    private function tables(): array
    {
        if (! Schema::hasTable('entity_metas')) {
            return [];
        }
        $tables = DB::table('entity_metas')->where('meta_key', 'published_table_name')->pluck('meta_value')
            ->filter(fn ($table) => is_string($table) && $table !== '' && Schema::hasTable($table));

        return $tables->merge($tables->map(fn (string $table) => app(EntitySchemaResolver::class)->metaTable($table)))
            ->filter()->unique()->values()->all();
    }
};
