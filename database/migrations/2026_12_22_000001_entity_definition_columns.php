<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What every entity has becomes a column (it was the meta "table_name"), and the definition
 * can say more about its table: whose record it is, what it belongs to, and whether the
 * generic entity API may write to it. See Support\EntityDefinitions.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('entities', 'table_name')) {
            Schema::table('entities', function (Blueprint $table) {
                $table->string('table_name', 64)->nullable()->after('slug')->index();
                $table->string('person_column', 64)->nullable()->after('table_name');
                $table->string('parent_table', 64)->nullable()->after('person_column');
                $table->string('parent_column', 64)->nullable()->after('parent_table');
                $table->boolean('api_writes')->default(true)->after('parent_column');
            });
        }

        foreach (DB::table('entity_metas')->where('meta_key', 'table_name')->get(['id', 'ref_parent', 'meta_value']) as $meta) {
            DB::table('entities')->where('id', $meta->ref_parent)->whereNull('table_name')->update(['table_name' => $meta->meta_value]);
        }
        DB::table('entity_metas')->where('meta_key', 'table_name')->delete();
    }

    public function down(): void
    {
        if (! Schema::hasColumn('entities', 'table_name')) {
            return;
        }
        foreach (DB::table('entities')->whereNotNull('table_name')->get(['id', 'table_name']) as $entity) {
            DB::table('entity_metas')->updateOrInsert(
                ['ref_parent' => $entity->id, 'meta_key' => 'table_name'],
                ['meta_value' => $entity->table_name, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]
            );
        }
        if (Schema::hasIndex('entities', ['table_name'])) {
            Schema::table('entities', fn (Blueprint $table) => $table->dropIndex(['table_name']));
        }
        Schema::table('entities', fn (Blueprint $table) => $table->dropColumn(['table_name', 'person_column', 'parent_table', 'parent_column', 'api_writes']));
    }
};
