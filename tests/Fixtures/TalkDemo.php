<?php

namespace Iquesters\Foundation\Tests\Fixtures;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Services\BusinessEntity\BusinessEntityService;
use Iquesters\Foundation\Support\EntityDefinitions;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\Uid;

/**
 * A hall and its talks (tests/database/migrations/…_create_talk_tables), as a module would have
 * them: closed for the generic API (api_writes), one business entity to save the talks of a hall
 * (only the ones sent) and one for the history.
 */
trait TalkDemo
{
    protected string $hall;

    /** @var array<string, string> title => uid */
    protected array $talks = [];

    protected function talkDemo(): void
    {
        MasterList::define('talk_status', 'Talk status', ['planned' => 'Planned', 'live' => 'Now', 'cancelled' => 'Cancelled'], locked: true);

        $this->talkEntity('halls', ['name' => ['type' => 'varchar', 'required' => true, 'nullable' => false]]);
        $this->talkEntity('talks', [
            'title' => ['type' => 'varchar', 'required' => true, 'nullable' => false],
            'speaker' => ['type' => 'varchar', 'personal' => true],
            'starts_at' => ['type' => 'datetime'],
            'status' => ['type' => 'bigint', 'master_data' => 'talk_status'],
        ], [['meta_key' => 'planned_starts_at', 'type' => 'datetime'], ['meta_key' => 'contact', 'type' => 'string', 'personal' => true]]);
        $this->talkEntity('talk_changes', [
            'hall_id' => ['type' => 'bigint', 'required' => true],
            'status' => ['type' => 'bigint', 'master_data' => 'entity_status'],
        ], [['meta_key' => 'later', 'type' => 'string']]);
        $this->talkEntity('talk_change_rows', [
            'talk_id' => ['type' => 'bigint', 'required' => true],
            'before_starts_at' => ['type' => 'datetime'],
            'after_starts_at' => ['type' => 'datetime'],
        ]);
        $this->talkEntity('hall_runs', [
            'organisation_id' => ['type' => 'bigint', 'required' => true, 'nullable' => false],
            'status' => ['type' => 'bigint', 'master_data' => 'entity_status'],
        ]);
        EntityDefinitions::forget();

        $entities = app(BusinessEntityService::class);
        $entities->create(['name' => 'Hall talks'], ['version' => 2, 'parts' => [
            ['alias' => 'hall', 'entity' => 'halls'],
            ['alias' => 'talks', 'entity' => 'talks', 'fields' => ['title', 'speaker', 'starts_at', 'status'], 'meta_fields' => ['planned_starts_at', 'contact'],
                'link' => ['type' => 'has_many', 'to' => 'hall', 'foreign_key' => 'hall_id', 'rows' => 'sent']],
        ]]);
        $entities->create(['name' => 'Talk change'], ['version' => 2, 'parts' => [
            ['alias' => 'change', 'entity' => 'talk_changes', 'fields' => ['hall_id', 'status'], 'meta_fields' => ['later']],
            ['alias' => 'rows', 'entity' => 'talk_change_rows', 'fields' => ['talk_id', 'before_starts_at', 'after_starts_at'],
                'link' => ['type' => 'has_many', 'to' => 'change', 'foreign_key' => 'change_id']],
        ]]);
        $entities->create(['name' => 'Hall run'], ['version' => 2, 'parts' => [
            ['alias' => 'run', 'entity' => 'hall_runs', 'fields' => ['organisation_id', 'status']],
        ]]);

        $this->hall = Uid::make();
        $hallId = DB::table('halls')->insertGetId(['uid' => $this->hall, 'name' => 'Main hall', 'created_by' => 0, 'updated_by' => 0]);
        foreach (['Welcome' => '2027-01-03 05:00:00', 'Panel' => '2027-01-03 06:00:00'] as $title => $startsAt) {
            $this->talks[$title] = Uid::make();
            DB::table('talks')->insert([
                'uid' => $this->talks[$title], 'hall_id' => $hallId, 'title' => $title, 'speaker' => 'Asha Roy', 'starts_at' => $startsAt,
                'status' => MasterList::id('talk_status', 'planned'), 'created_by' => 0, 'updated_by' => 0,
            ]);
        }
    }

    protected function talk(string $title): ?Talk
    {
        return Talk::query()->where('uid', $this->talks[$title])->first();
    }

    private function talkEntity(string $table, array $fields, array $metaFields = []): void
    {
        DB::table('entities')->insert([
            'uid' => Uid::make(), 'entity_name' => $table, 'slug' => $table, 'table_name' => $table, 'api_writes' => false,
            'fields' => json_encode(array_map(fn (string $name) => $fields[$name] + ['name' => $name, 'label' => ucfirst($name)], array_combine(array_keys($fields), array_keys($fields)))),
            'meta_fields' => json_encode($metaFields),
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
