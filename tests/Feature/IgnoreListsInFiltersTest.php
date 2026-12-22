<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Iquesters\Foundation\Tests\TestCase;

class IgnoreListsInFiltersTest extends TestCase
{
    public function test_a_list_where_a_filter_is_text_is_ignored_and_the_rest_stays(): void
    {
        Route::get('some-list', fn (Request $request) => [
            'search' => (string) $request->query('search', ''),
            'status' => (string) $request->query('status', ''),
            'sort' => (string) $request->input('sort', ''),
            'days' => $request->query('days'),
        ]);

        $this->getJson('/some-list?search[]=x&status[a]=b&sort[]=name&days[]=1&days[]=2')->assertOk()
            ->assertExactJson(['search' => '', 'status' => '', 'sort' => '', 'days' => ['1', '2']]);
        $this->getJson('/some-list?search=asha&status=paid&sort=-name')->assertOk()
            ->assertExactJson(['search' => 'asha', 'status' => 'paid', 'sort' => '-name', 'days' => null]);
    }
}
