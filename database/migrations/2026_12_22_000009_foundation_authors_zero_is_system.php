<?php

use Illuminate\Database\Migrations\Migration;
use Iquesters\Foundation\Database\SchemaHardening;

/**
 * created_by / updated_by: a user's id, 0 for the system, empty when our code forgot to say who
 * (foundation Support\Author). Their foreign keys to users go (there is no user 0) and the
 * database fills in nothing by itself. The empty ones here meant the system: they become 0.
 */
return new class extends Migration
{
    private array $tables = [
        'master_data', 'master_data_metas', 'modules', 'module_metas',
        'entities', 'entity_metas', 'navigations', 'navigation_metas',
        'api_logs', 'api_log_metas', 'queues', 'queue_metas',
        'module_settings', 'business_entities', 'business_entity_metas', 'navigation_items',
        'navigation_item_metas', 'activities', 'activity_metas',
    ];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            SchemaHardening::authors($table);
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            SchemaHardening::authorsBack($table);
        }
    }
};
