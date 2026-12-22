<?php

namespace Iquesters\Foundation\Tests\Feature;

use Iquesters\Foundation\Models\Entity;
use Iquesters\Foundation\Models\MasterData;
use Iquesters\Foundation\Support\EntityDefinitions;
use Iquesters\Foundation\Tests\TestCase;

/** The added fields of a record, one way for every model (System\Traits\HasMetas). */
class HasMetasTest extends TestCase
{
    public function test_values_are_saved_read_and_removed_the_same_way_under_both_names(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user);
        $record = MasterData::create(['key' => 'food', 'value' => 'Food', 'status' => 'active']);

        $record->setMeta('sort', 3);
        $record->setMetas(['on' => true, 'list' => ['a', 'b']]);
        $this->assertSame(['3', '1', '["a","b"]'], [$record->getMeta('sort'), $record->getMetaValue('on'), $record->getMeta('list')]);
        $this->assertSame($user->id, (int) $record->metas()->first()->created_by);

        $record->setMetaValue('sort', 4);
        $this->assertSame(1, $record->metas()->where('meta_key', 'sort')->count());
        $this->assertSame('4', $record->fresh('metas')->getMeta('sort'));
        $this->assertSame('none', $record->getMeta('missing', 'none'));

        $record->removeMeta('sort');
        $this->assertSame(['list' => '["a","b"]', 'on' => '1'], collect($record->metaValues())->sortKeys()->all());
    }

    public function test_a_row_switched_off_counts_as_not_there(): void
    {
        $record = MasterData::create(['key' => 'food', 'value' => 'Food', 'status' => 'active']);
        $record->setMeta('icon', 'leaf');
        $record->metas()->update(['status' => 'inactive']);

        $this->assertNull($record->getMeta('icon'));
        $this->assertNull($record->fresh('metas')->getMeta('icon'));
        $record->setMeta('icon', 'star'); // back on
        $this->assertSame('star', $record->getMeta('icon'));
    }

    public function test_the_definition_knows_the_type_of_an_added_field(): void
    {
        Entity::create(['uid' => 'm1', 'entity_name' => 'master_data', 'table_name' => 'master_data', 'status' => 'active', 'meta_fields' => [
            'sort' => ['meta_key' => 'sort', 'type' => 'integer'],
            'on' => ['meta_key' => 'on', 'type' => 'boolean'],
        ]]);

        $this->assertTrue(EntityDefinitions::metaFits('master_data', 'sort', '3'));
        $this->assertFalse(EntityDefinitions::metaFits('master_data', 'sort', 'three'));
        $this->assertFalse(EntityDefinitions::metaFits('master_data', 'on', 'maybe'));
        $this->assertTrue(EntityDefinitions::metaFits('master_data', 'sort', ''));
        $this->assertTrue(EntityDefinitions::metaFits('master_data', 'unknown', 'anything'));
    }
}
