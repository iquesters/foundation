<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The order of a master data list's choices, chosen by an admin (0: by name). See Support\MasterList. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('master_data', 'sort')) {
            Schema::table('master_data', function (Blueprint $table) {
                $table->integer('sort')->default(0)->after('value');
            });
        }
        if (! Schema::hasIndex('master_data', ['parent_id', 'sort'])) {
            Schema::table('master_data', fn (Blueprint $table) => $table->index(['parent_id', 'sort']));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('master_data', ['parent_id', 'sort'])) {
            Schema::table('master_data', fn (Blueprint $table) => $table->dropIndex(['parent_id', 'sort']));
        }
        if (Schema::hasColumn('master_data', 'sort')) {
            Schema::table('master_data', fn (Blueprint $table) => $table->dropColumn('sort'));
        }
    }
};
