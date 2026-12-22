<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Models\MasterData;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\Tests\TestCase;

/** Choices that live in master data: an admin changes one, every form follows. */
class MasterListTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MasterList::define('size', 'Size', ['s' => 'Small', 'm' => 'Medium', 'l' => 'Large']);
    }

    private function row(string $key): MasterData
    {
        $parent = MasterData::query()->where('key', 'size')->where('parent_id', 0)->sole();

        return MasterData::query()->where('parent_id', $parent->id)->where('key', $key)->sole();
    }

    public function test_a_list_works_before_its_seeder_ran(): void
    {
        $this->assertSame(['s' => 'Small', 'm' => 'Medium', 'l' => 'Large'], MasterList::choices('size'));
        $this->assertSame(['s', 'm'], MasterList::keys('size', ['l']));
        $this->assertSame([], MasterList::choices('unknown'));
    }

    public function test_an_admins_change_shows_at_once_and_stays_after_seeding_again(): void
    {
        MasterList::seed('size');
        $this->assertSame(['s', 'm', 'l'], MasterList::keys('size'));

        $this->row('m')->update(['value' => 'Regular', 'sort' => 1]);
        $this->row('l')->update(['status' => 'inactive']);

        $this->assertSame([['value' => 'm', 'label' => 'Regular'], ['value' => 's', 'label' => 'Small']], MasterList::options('size'));
        // Hidden: not offered, but an answer saved before still has its words.
        $this->assertSame('Large', MasterList::label('size', 'l'));
        $this->assertSame('odd', MasterList::label('size', 'odd'));
        $this->assertNull(MasterList::label('size', ''));

        MasterList::define('size', 'Size', ['s' => 'Small', 'm' => 'Medium', 'l' => 'Large', 'xl' => 'Extra large']);
        MasterList::seed('size');
        $this->assertSame(['m' => 'Regular', 's' => 'Small', 'xl' => 'Extra large'], MasterList::choices('size'));
        $this->assertSame(1, MasterData::query()->where('key', 'size')->where('parent_id', 0)->count());
    }

    public function test_a_list_with_every_choice_hidden_offers_none(): void
    {
        MasterList::seed('size');
        foreach (['s', 'm', 'l'] as $key) {
            $this->row($key)->update(['status' => 'inactive']);
        }

        $this->assertSame([], MasterList::options('size'));
    }

    public function test_a_form_names_the_list(): void
    {
        $this->assertSame(['optionsFrom' => ['master_data' => 'size']], MasterList::from('size'));
        $this->assertSame(['optionsFrom' => ['master_data' => 'size', 'exclude' => ['l'], 'empty' => '—']], MasterList::from('size', ['l'], '—'));
    }

    public function test_the_lists_are_read_once_per_request(): void
    {
        MasterList::seed('size');
        DB::enableQueryLog();
        MasterList::keys('size');
        $first = count(DB::getQueryLog());
        MasterList::options('size');
        MasterList::label('size', 's');

        $this->assertSame($first, count(DB::getQueryLog()));
    }

    public function test_countries_are_a_list_too_and_the_default_code_is_a_setting(): void
    {
        MasterList::seed(Phone::LIST);

        $this->assertContains('+91', Phone::codes());
        $this->assertSame('+91', Phone::defaultCode());
        $this->assertContains('+91', array_column(MasterList::options(Phone::LIST), 'value'));
    }
}
