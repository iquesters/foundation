<?php

use Illuminate\Database\Migrations\Migration;
use Iquesters\Foundation\Database\UidUpgrade;

/**
 * Foundation's uids become UUIDv7 (see Support\Uid): each old ULID becomes its UUID by the
 * fixed rule, and is kept in `legacy_uid`. Nothing is deleted, and it can run again.
 * Also the entity uids saved in business entity definitions ("entity_uid").
 *
 * Tables made for entities in the admin (EntityController) are not changed here: they may
 * belong to other modules, which convert their own; new rows in a table still 26 wide get a
 * ULID (Uid::makeFor()).
 */
return new class extends Migration
{
    private const TABLES = ['modules', 'entities', 'navigations', 'navigation_items', 'business_entities', 'queues', 'api_logs'];

    public function up(): void
    {
        UidUpgrade::tables(self::TABLES);
        UidUpgrade::jsonKeys('business_entities', 'definition', ['entity_uid']);
    }

    public function down(): void
    {
        // The business entities' parts first, while entities still hold both values.
        UidUpgrade::restoreJsonKeys('business_entities', 'definition', ['entity_uid'], ['entities']);
        UidUpgrade::restore(self::TABLES);
    }
};
