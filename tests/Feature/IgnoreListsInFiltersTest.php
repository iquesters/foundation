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

    public function test_the_entity_apis_keep_their_own_filters(): void
    {
        $seen = fn (Request $request) => ['query' => $request->query()];
        foreach (['api/demo/v1/entity/list/{name}', 'api/demo/v1/business-entity/list/{name}', 'api/entity/list/{name}', 'some-page'] as $path) {
            Route::get($path, $seen);
        }

        foreach (['/api/demo/v1/entity/list/users', '/api/demo/v1/business-entity/list/users', '/api/entity/list/users'] as $url) {
            $this->getJson($url.'?status[neq]=deleted&q[like]=a')->assertExactJson(['query' => ['status' => ['neq' => 'deleted'], 'q' => ['like' => 'a']]]);
            // Not a filter: a list, an unknown operator, a list inside, text search and sorting.
            $this->getJson($url.'?status[]=x&q[abc]=x&search[eq]=x&sort[eq]=x')->assertExactJson(['query' => []]);
            $this->getJson($url.'?status[in][]=x')->assertExactJson(['query' => []]);
        }
        $this->getJson('/some-page?status[neq]=deleted')->assertExactJson(['query' => []]);
    }
}
